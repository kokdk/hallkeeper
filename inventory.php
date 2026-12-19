<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';

secure_start();
// Plain 404 for anyone without permission, visitors included (a redirect to the sign-in page would reveal that the page exists)
$seeNotes = can('notes', 'view');
$seeHandovers = can('zimmet', 'view');
if (!$seeNotes && !$seeHandovers) not_found();

$uid = (int)$_SESSION['uid'];
$rooms = db()->query('SELECT id, name FROM rooms ORDER BY sort_no, id')->fetchAll();
$roomNames = array_column($rooms, 'name', 'id');
$errors = [];

$validDate = fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id = (int)($_POST['id'] ?? 0);
    $roomId = (int)($_POST['room_id'] ?? 0);
    $note = trim((string)($_POST['note'] ?? ''));
    $need = ['add_note' => ['notes', 'add'], 'edit_note' => ['notes', 'edit'], 'del_note' => ['notes', 'del'],
             'add_ho' => ['zimmet', 'add'], 'return_ho' => ['zimmet', 'edit'], 'del_ho' => ['zimmet', 'del']][$action] ?? null;
    if (!$need || !can(...$need)) not_found();

    if ($action === 'add_note' || $action === 'edit_note') {
        if ($note === '' || mb_strlen($note) > 500) $errors[] = 'The note cannot be empty and can be at most 500 characters.';
        if ($action === 'add_note' && !isset($roomNames[$roomId])) $errors[] = 'Select a valid classroom.';
        if (!$errors) {
            if ($action === 'add_note') {
                db()->prepare('INSERT INTO room_notes (room_id, note, updated_by) VALUES (?, ?, ?)')->execute([$roomId, $note, $uid]);
            } else {
                db()->prepare('UPDATE room_notes SET note=?, updated_by=? WHERE id=?')->execute([$note, $uid, $id]);
            }
            audit($action === 'add_note' ? 'room_note_add' : 'room_note_edit', 'room_notes', ['id' => $id ?: null, 'room' => $roomId ?: null]);
        }
    } elseif ($action === 'add_ho') {
        $teacher = trim((string)($_POST['teacher'] ?? ''));
        $item = trim((string)($_POST['item'] ?? ''));
        $given = (string)($_POST['given_on'] ?? '');
        if (!isset($roomNames[$roomId])) $errors[] = 'Select a valid classroom.';
        if ($teacher === '' || mb_strlen($teacher) > 100) $errors[] = 'Instructor name is required (at most 100 characters).';
        if ($item === '' || mb_strlen($item) > 100) $errors[] = 'The handed-over item is required (at most 100 characters).';
        if (!$validDate($given)) $errors[] = 'The handover date is invalid.';
        if (mb_strlen($note) > 300) $errors[] = 'The note can be at most 300 characters.';
        if (!$errors) {
            db()->prepare('INSERT INTO handovers (room_id, teacher, item, given_on, note, created_by) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$roomId, $teacher, $item, $given, $note !== '' ? $note : null, $uid]);
            audit('handover_add', 'handovers', ['room' => $roomId, 'teacher' => $teacher, 'item' => $item]);
        }
    } elseif ($action === 'return_ho') {
        // The return date cannot be before the hand-over date
        db()->prepare('UPDATE handovers SET returned_on = GREATEST(CURDATE(), given_on) WHERE id=? AND returned_on IS NULL')->execute([$id]);
        audit('handover_return', 'handovers', ['id' => $id]);
    } else {
        trash_delete($action === 'del_note' ? 'room_note' : 'handover', $id);
        audit($action === 'del_note' ? 'room_note_delete' : 'handover_delete', $action === 'del_note' ? 'room_notes' : 'handovers', ['id' => $id]);
    }
    if (!$errors) {
        header('Location: inventory.php?' . preg_replace('/[^A-Za-z0-9=&%+._-]/', '', (string)($_POST['back'] ?? '')));
        exit;
    }
}

// ── Filtreler ──
$fRoom = (int)($_GET['room'] ?? 0);
if (!isset($roomNames[$fRoom])) $fRoom = 0;
$fTeacher = trim((string)($_GET['teacher'] ?? ''));
$fOpen = !empty($_GET['open']);
$back = http_build_query(array_filter(['room' => $fRoom ?: null, 'teacher' => $fTeacher ?: null, 'open' => $fOpen ? 1 : null]));

$sqlNotes = 'SELECT n.id, n.room_id, n.note, n.updated_at, u.username FROM room_notes n LEFT JOIN users u ON u.id = n.updated_by'
          . ($fRoom ? ' WHERE n.room_id = ?' : '') . ' ORDER BY n.room_id, n.updated_at DESC';
$st = db()->prepare($sqlNotes);
$st->execute($fRoom ? [$fRoom] : []);
$notes = $st->fetchAll();

$where = [];
$args = [];
if ($fRoom) { $where[] = 'h.room_id = ?'; $args[] = $fRoom; }
if ($fTeacher !== '') { $where[] = 'h.teacher = ?'; $args[] = $fTeacher; }
if ($fOpen) $where[] = 'h.returned_on IS NULL';
$st = db()->prepare('SELECT h.* FROM handovers h' . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
    . ' ORDER BY (h.returned_on IS NULL) DESC, h.given_on DESC, h.id DESC LIMIT 300');
$st->execute($args);
$handovers = $st->fetchAll();

// Keep teacher names consistent: suggest names from the schedule and earlier hand-overs
$teachers = db()->query("SELECT instructor AS t FROM schedule WHERE instructor IS NOT NULL AND instructor <> ''
                         UNION SELECT teacher FROM handovers ORDER BY t")->fetchAll(PDO::FETCH_COLUMN);
$items = array_values(array_unique(array_merge(array_map('t', ['Key', 'Spare key', 'Remote control']),
    db()->query('SELECT DISTINCT item FROM handovers ORDER BY item')->fetchAll(PDO::FETCH_COLUMN))));

page_head('Notes and Handovers', 'inventory');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title"><?= $fRoom ? e($roomNames[$fRoom]) . ' — Notes and Handovers' : 'Classroom Notes and Handovers' ?></h1>
        <div class="page-subtitle">Short notes about classrooms and what was handed to whom (key, spare key…)</div>
    </div>
</div>

<?php foreach ($errors as $er): ?>
    <div class="alert alert-error"><?= e(t($er)) ?></div>
<?php endforeach ?>

<form method="get" class="se-filter-form card" style="display:flex; gap:10px; flex-wrap:wrap; align-items:flex-end; padding:14px 16px;">
    <div><label class="form-label" for="zRoom">Classroom</label>
        <select id="zRoom" name="room" class="form-control">
            <option value="">All</option>
            <?php foreach ($rooms as $r): ?><option value="<?= (int)$r['id'] ?>" <?= $fRoom === (int)$r['id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option><?php endforeach ?>
        </select></div>
    <div><label class="form-label" for="zTeacher">Instructor</label>
        <input id="zTeacher" name="teacher" class="form-control" list="zTeachers" value="<?= e($fTeacher) ?>" placeholder="All"></div>
    <label style="display:flex; gap:6px; align-items:center; min-height:40px;"><input type="checkbox" name="open" value="1" <?= $fOpen ? 'checked' : '' ?>> Only items not returned</label>
    <button class="btn btn-secondary">Filter</button>
</form>
<datalist id="zTeachers"><?php foreach ($teachers as $t): ?><option value="<?= e($t) ?>"><?php endforeach ?></datalist>
<datalist id="zItems"><?php foreach ($items as $t): ?><option value="<?= e($t) ?>"><?php endforeach ?></datalist>

<?php if ($seeNotes): ?>
<h2 class="se-section-title" style="margin-top:20px;">Classroom notes</h2>
<div class="card" style="padding:0; overflow:hidden;">
    <?php if (!$notes): ?><p style="padding:16px; color:var(--text-secondary); margin:0;">No notes yet.</p><?php endif ?>
    <?php foreach ($notes as $n): ?>
        <form method="post" class="z-note-row">
            <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$n['id'] ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
            <?php if (!$fRoom): ?><span class="room-pill"><?= e($roomNames[$n['room_id']] ?? '?') ?></span><?php endif ?>
            <input name="note" class="form-control" maxlength="500" value="<?= e($n['note']) ?>" aria-label="Note" <?= can('notes', 'edit') ? '' : 'readonly' ?>>
            <span class="z-meta"><?= e(date('d.m.Y', strtotime($n['updated_at']))) ?><?= $n['username'] ? ' · ' . e($n['username']) : '' ?></span>
            <?php if (can('notes', 'edit')): ?><button name="action" value="edit_note" class="btn btn-secondary btn-sm">Save</button><?php endif ?>
            <?php if (can('notes', 'del')): ?><button name="action" value="del_note" class="btn btn-danger btn-sm" onclick="return confirm('Delete the note?')">Delete</button><?php endif ?>
        </form>
    <?php endforeach ?>
    <?php if (can('notes', 'add')): ?>
    <form method="post" class="z-note-row z-add">
        <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>">
        <?php if ($fRoom): ?><input type="hidden" name="room_id" value="<?= $fRoom ?>">
        <?php else: ?><select name="room_id" class="form-control" aria-label="Classroom" required><option value="">Classroom…</option><?php foreach ($rooms as $r): ?><option value="<?= (int)$r['id'] ?>"><?= e($r['name']) ?></option><?php endforeach ?></select><?php endif ?>
        <input name="note" class="form-control" maxlength="500" placeholder="New note, e.g. The classroom key was handed over" aria-label="New note" required>
        <button name="action" value="add_note" class="btn btn-primary btn-sm">+ Add note</button>
    </form>
    <?php endif ?>
</div>
<?php endif ?>

<?php if ($seeHandovers): ?>
<h2 class="se-section-title" style="margin-top:24px;">Handovers</h2>
<?php if (can('zimmet', 'add')): ?>
<form method="post" class="card z-ho-form">
    <?= csrf_field() ?><input type="hidden" name="back" value="<?= e($back) ?>">
    <div><label class="form-label" for="hRoom">Classroom</label>
        <select id="hRoom" name="room_id" class="form-control" required>
            <option value="">Select…</option>
            <?php foreach ($rooms as $r): ?><option value="<?= (int)$r['id'] ?>" <?= $fRoom === (int)$r['id'] ? 'selected' : '' ?>><?= e($r['name']) ?></option><?php endforeach ?>
        </select></div>
    <div><label class="form-label" for="hTeacher">Instructor</label><input id="hTeacher" name="teacher" class="form-control" list="zTeachers" maxlength="100" value="<?= e($fTeacher) ?>" required></div>
    <div><label class="form-label" for="hItem">Handed over</label><input id="hItem" name="item" class="form-control" list="zItems" maxlength="100" placeholder="Key" required></div>
    <div><label class="form-label" for="hDate">Date</label><input id="hDate" type="date" name="given_on" class="form-control" value="<?= date('Y-m-d') ?>" required></div>
    <div style="flex:2 1 200px;"><label class="form-label" for="hNote">Note (optional)</label><input id="hNote" name="note" class="form-control" maxlength="300"></div>
    <button name="action" value="add_ho" class="btn btn-primary">+ Add handover</button>
</form>
<?php endif ?>

<div class="card" style="padding:0; overflow:hidden; margin-top:12px;">
    <table class="se-table">
        <thead><tr><th>Classroom</th><th>Instructor</th><th>Handed over</th><th>Given on</th><th>Status</th><th>Note</th><th></th></tr></thead>
        <tbody>
        <?php if (!$handovers): ?><tr><td colspan="7" style="color:var(--text-secondary);">No records.</td></tr><?php endif ?>
        <?php foreach ($handovers as $h): $open = $h['returned_on'] === null; ?>
            <tr class="<?= $open ? 'z-open' : 'z-closed' ?>">
                <td data-label="Classroom"><a href="inventory.php?room=<?= (int)$h['room_id'] ?>"><?= e($roomNames[$h['room_id']] ?? '?') ?></a></td>
                <td data-label="Instructor"><a href="inventory.php?teacher=<?= urlencode($h['teacher']) ?>"><?= e($h['teacher']) ?></a></td>
                <td data-label="Handed over"><?= e($h['item']) ?></td>
                <td data-label="Given on"><?= e(date('d.m.Y', strtotime($h['given_on']))) ?></td>
                <td data-label="Status"><?= $open ? '<span class="chip chip-yellow chip-sm">With the instructor</span>' : '<span class="chip chip-green chip-sm">Returned ' . e(date('d.m.Y', strtotime($h['returned_on']))) . '</span>' ?></td>
                <td data-label="Note"><?= e($h['note'] ?? '') ?></td>
                <td class="se-actions">
                    <form method="post" style="display:inline-flex; gap:6px;">
                        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$h['id'] ?>"><input type="hidden" name="back" value="<?= e($back) ?>">
                        <?php if ($open && can('zimmet', 'edit')): ?><button name="action" value="return_ho" class="btn btn-secondary btn-sm">Returned</button><?php endif ?>
                        <?php if (can('zimmet', 'del')): ?><button name="action" value="del_ho" class="btn btn-danger btn-sm" onclick="return confirm('Delete the record?')">Delete</button><?php endif ?>
                    </form>
                </td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
</div>
<?php endif ?>

<?php page_foot(); ?>
