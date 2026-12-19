<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';

secure_start();
// Adding / editing / deleting halls is open only to the owner account and people with the halls permission
// Plain 404 for anyone without permission, visitors included (a redirect to the sign-in page would reveal that the page exists)
if (!can_manage_rooms()) not_found();

$errors = [];
$success = '';
$action = (string)($_POST['action'] ?? '');

// ── POST actions (add / edit / delete a hall) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // 1. Add a new hall
    if ($action === 'add_room') {
        require_can('rooms', 'add');
        $name    = trim((string)($_POST['name'] ?? ''));
        $sort_no = (int)($_POST['sort_no'] ?? 0);

        if ($name === '') {
            $errors[] = 'The hall name cannot be empty.';
        } elseif (mb_strlen($name) > 40) {
            $errors[] = 'The hall name can be at most 40 characters.';
        }

        if ($sort_no > 255) {
            $errors[] = 'The order number can be at most 255.';
        }

        if (empty($errors)) {
            try {
                // Find the largest ID and use the next one
                $nextId = (int)db()->query("SELECT COALESCE(MAX(id), 0) + 1 FROM rooms")->fetchColumn();
                if ($nextId > 255) {
                    throw new \RuntimeException('The hall limit (255) has been reached.');
                }
                if ($sort_no <= 0) {
                    $sort_no = min($nextId, 255);
                }

                $st = db()->prepare("INSERT INTO rooms (id, name, sort_no) VALUES (?, ?, ?)");
                $st->execute([$nextId, $name, $sort_no]);

                audit('room_add', 'rooms', ['id' => $nextId, 'name' => $name, 'sort_no' => $sort_no]);
                $success = t('Hall «%s» created successfully.', $name);
            } catch (\PDOException $ex) { // PDOException is also a RuntimeException; it must be caught first
                if ($ex->getCode() == 23000) {
                    $errors[] = 'A hall with this name already exists. Please enter a different name.';
                } else {
                    error_log('DB error: ' . $ex->getMessage()); $errors[] = 'An error occurred while saving.';
                }
            } catch (\RuntimeException $ex) {
                $errors[] = $ex->getMessage();
            }
        }
    }

    // 2. Edit a hall
    if ($action === 'edit_room') {
        require_can('rooms', 'edit');
        $id      = (int)($_POST['id'] ?? 0);
        $name    = trim((string)($_POST['name'] ?? ''));
        $sort_no = (int)($_POST['sort_no'] ?? 0);

        if ($id <= 0) {
            $errors[] = 'Invalid hall ID.';
        }
        if ($name === '') {
            $errors[] = 'The hall name cannot be empty.';
        } elseif (mb_strlen($name) > 40) {
            $errors[] = 'The hall name can be at most 40 characters.';
        }
        if ($sort_no < 0 || $sort_no > 255) {
            $errors[] = 'The order number must be between 0 and 255.';
        }

        if (empty($errors)) {
            try {
                $st = db()->prepare("UPDATE rooms SET name = ?, sort_no = ? WHERE id = ?");
                $st->execute([$name, $sort_no, $id]);

                audit('room_edit', 'rooms', ['id' => $id, 'name' => $name, 'sort_no' => $sort_no]);
                $success = t('Hall «%s» updated successfully.', $name);
            } catch (\PDOException $ex) {
                if ($ex->getCode() == 23000) {
                    $errors[] = 'A hall with this name already exists.';
                } else {
                    error_log('DB error: ' . $ex->getMessage()); $errors[] = 'An error occurred while saving.';
                }
            }
        }
    }

    // 3. Delete a hall
    if ($action === 'delete_room') {
        require_can('rooms', 'del');
        $id = (int)($_POST['id'] ?? 0);

        if ($id <= 0) {
            $errors[] = 'Invalid hall ID.';
        } else {
            // Check for classes/events in this hall
            $cnt = db()->prepare("SELECT (SELECT COUNT(*) FROM schedule WHERE room_id = ?), (SELECT COUNT(*) FROM incidents WHERE room_id = ?), (SELECT COUNT(*) FROM schedule_overrides WHERE new_room_id = ? AND override_date >= CURDATE())");
            $cnt->execute([$id, $id, $id]);
            [$schedCount, $incCount, $ovCount] = array_map('intval', $cnt->fetch(PDO::FETCH_NUM));

            if ($schedCount > 0) {
                $errors[] = "This hall has $schedCount active classes/events. Move them to another hall or delete them before deleting the hall.";
            } elseif ($ovCount > 0) {
                $errors[] = "There are $ovCount upcoming classes temporarily moved to this hall. Remove these temporary changes first.";
            } elseif ($incCount > 0) {
                $errors[] = "This hall has $incCount fault/issue records. Clear them first.";
            } else {
                try {
                    $prev = db()->prepare("SELECT name FROM rooms WHERE id = ?");
                    $prev->execute([$id]);
                    $roomName = (string)$prev->fetchColumn();

                    db()->prepare("DELETE FROM rooms WHERE id = ?")->execute([$id]);
                    audit('room_delete', 'rooms', ['id' => $id, 'name' => $roomName]);
                    $success = t('Hall «%s» was deleted.', $roomName);
                } catch (\PDOException $ex) {
                    error_log('Hall delete error: ' . $ex->getMessage()); $errors[] = 'The hall could not be deleted: it has programs or records linked to it.';
                }
            }
        }
    }
}

// List the halls and their number of classes
$rooms = db()->query("
    SELECT r.*, 
           (SELECT COUNT(*) FROM schedule s WHERE s.room_id = r.id AND s.status <> 'cancelled') AS active_events,
           (SELECT COUNT(*) FROM incidents i WHERE i.room_id = r.id AND i.status <> 'resolved') AS open_issues
    FROM rooms r 
    ORDER BY r.sort_no ASC, r.id ASC
")->fetchAll();

page_head('Hall & Classroom Management', 'rooms');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Hall &amp; Classroom Management</h1>
        <div class="page-subtitle">Add, edit or reorder the halls of the cultural center</div>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <a href="schedule_edit.php" class="btn btn-secondary">← Back to Program Management</a>
        <?php if (can('rooms', 'add')): ?>
        <button class="btn btn-primary" type="button" id="openAddRoomBtn">
            + Add New Hall
        </button>
        <?php endif ?>
    </div>
</div>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<div class="card" style="padding: 0; overflow: hidden;">
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th style="width: 80px;">Order No.</th>
                    <th>Hall / Classroom Name</th>
                    <th>Active Classes / Events</th>
                    <th>Fault Report</th>
                    <th style="text-align: right; width: 220px;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rooms)): ?>
                    <tr>
                        <td colspan="5" style="text-align: center; padding: 36px; color: var(--text-secondary);">
                            There are no halls yet. You can start by adding a new hall.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($rooms as $rm): ?>
                        <tr>
                            <td>
                                <span class="chip chip-grey" style="font-weight: 700;">#<?= (int)$rm['sort_no'] ?></span>
                            </td>
                            <td>
                                <strong style="font-size: 15px; color: var(--text-primary);"><?= e($rm['name']) ?></strong>
                            </td>
                            <td>
                                <?php if ((int)$rm['active_events'] > 0): ?>
                                    <span class="chip chip-blue chip-sm"><?= (int)$rm['active_events'] ?> Active Programs</span>
                                <?php else: ?>
                                    <span style="font-size: 13px; color: var(--text-tertiary);">Free (Nothing Scheduled)</span>
                                <?php endif ?>
                            </td>
                            <td>
                                <?php if ((int)$rm['open_issues'] > 0): ?>
                                    <span class="chip chip-red chip-sm"><?= (int)$rm['open_issues'] ?> Open Faults</span>
                                <?php else: ?>
                                    <span style="font-size: 13px; color: var(--success);">No issues</span>
                                <?php endif ?>
                            </td>
                            <td style="text-align: right; white-space: nowrap;">
                                <a href="index.php?v=rooms&amp;room=<?= (int)$rm['id'] ?>" class="btn btn-secondary btn-sm" title="View Occupancy Chart">
                                    Chart
                                </a>
                                <?php if (can('rooms', 'edit')): ?>
                                <button 
                                    type="button" 
                                    class="btn btn-secondary btn-sm edit-room-btn"
                                    data-id="<?= (int)$rm['id'] ?>"
                                    data-name="<?= e($rm['name']) ?>"
                                    data-sort="<?= (int)$rm['sort_no'] ?>"
                                >
                                    Edit
                                </button>
                                <?php endif ?>
                                <?php if (can('rooms', 'del')): ?>
                                <form method="post" style="display: inline-block; margin-left: 4px;" onsubmit="return confirm('Are you sure you want to delete the hall «<?= e($rm['name']) ?>»?');">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="delete_room">
                                    <input type="hidden" name="id" value="<?= (int)$rm['id'] ?>">
                                    <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                </form>
                                <?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                <?php endif ?>
            </tbody>
        </table>
    </div>
</div>

<!-- ── Add / edit hall dialog ── -->
<div class="modal-backdrop" id="roomModal" aria-hidden="true">
    <div class="modal-box" style="max-width: 480px;">
        <div class="modal-header">
            <h3 class="modal-title" id="roomModalTitle">Add New Hall</h3>
            <button class="modal-close-btn" type="button" id="closeRoomModal">&times;</button>
        </div>
        <form method="post" id="roomForm">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" id="room_action" value="add_room">
            <input type="hidden" name="id" id="room_id" value="0">

            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label" for="room_name">Hall / Classroom Name *</label>
                    <input 
                        type="text" 
                        class="form-control" 
                        id="room_name" 
                        name="name" 
                        placeholder="E.g. Dance Studio, Main Hall..." 
                        required 
                        maxlength="40"
                    >
                </div>

                <div class="form-group">
                    <label class="form-label" for="room_sort_no">Display Order</label>
                    <input 
                        type="number" 
                        class="form-control" 
                        id="room_sort_no" 
                        name="sort_no" 
                        placeholder="E.g. 1, 2, 3..." 
                        min="1" 
                        max="255"
                        value="1"
                    >
                    <div style="font-size: 11.5px; color: var(--text-tertiary); margin-top: 3px;">
                        Sets the order in menus and charts (1 is at the top).
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="cancelRoomModal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="saveRoomBtn">Save Hall</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal       = document.getElementById('roomModal');
    const openAddBtn  = document.getElementById('openAddRoomBtn');
    const closeBtn    = document.getElementById('closeRoomModal');
    const cancelBtn   = document.getElementById('cancelRoomModal');
    const form        = document.getElementById('roomForm');
    const modalTitle  = document.getElementById('roomModalTitle');
    const actionInput = document.getElementById('room_action');
    const idInput     = document.getElementById('room_id');
    const nameInput   = document.getElementById('room_name');
    const sortInput   = document.getElementById('room_sort_no');

    function openModal() {
        modal.classList.add('show');
    }
    function closeModal() {
        modal.classList.remove('show');
    }

    if (openAddBtn) {
        openAddBtn.addEventListener('click', function () {
            form.reset();
            actionInput.value = 'add_room';
            idInput.value = '0';
            modalTitle.textContent = T('Add New Hall');
            openModal();
            setTimeout(() => nameInput.focus(), 100);
        });
    }

    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);

    document.querySelectorAll('.edit-room-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            actionInput.value = 'edit_room';
            idInput.value = btn.dataset.id;
            nameInput.value = btn.dataset.name;
            sortInput.value = btn.dataset.sort;
            modalTitle.textContent = T('Edit Hall:') + ' ' + btn.dataset.name;
            openModal();
            setTimeout(() => nameInput.focus(), 100);
        });
    });
});
</script>

<?php page_foot(); ?>
