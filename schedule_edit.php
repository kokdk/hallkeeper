<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/conflicts.php';

secure_start();
if (!can('program', 'add') && !can('program', 'edit')) not_found();
$canAdd = can('program', 'add');
$canEdit = can('program', 'edit');
$canDel = can('program', 'del');

$errors = [];
$success = '';
$warnings = [];
$action = $_POST['action'] ?? '';

// List the rooms
$rooms = db()->query("SELECT * FROM rooms ORDER BY sort_no ASC")->fetchAll();

// ── Form actions (add / update / delete) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // 1. Delete
    if ($action === 'delete') {
        require_can('program', 'del');
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $prev = db()->prepare("SELECT * FROM schedule WHERE id=?");
            $prev->execute([$id]);
            $prevData = $prev->fetch();

            trash_delete('schedule', $id);
            audit('schedule_delete', 'schedule', ['id' => $id, 'title' => $prevData['title'] ?? '']);
            $success = 'Program record moved to Deleted.';
        }
    }

    // 2. Save (add new or update)
    if ($action === 'save') {
        $id         = (int)($_POST['id'] ?? 0);
        require_can('program', $id > 0 ? 'edit' : 'add');
        $room_id    = (int)($_POST['room_id'] ?? 0);
        $kind       = (string)($_POST['kind'] ?? 'weekly');
        $weekday    = !empty($_POST['weekday']) ? (int)$_POST['weekday'] : null;
        $start_date = !empty($_POST['start_date']) ? (string)$_POST['start_date'] : null;
        $end_date   = !empty($_POST['end_date']) ? (string)$_POST['end_date'] : null;
        $start_time = !empty($_POST['start_time']) ? substr((string)$_POST['start_time'], 0, 5) . ':00' : null;
        $end_time   = !empty($_POST['end_time']) ? substr((string)$_POST['end_time'], 0, 5) . ':00' : null;
        $title      = trim((string)($_POST['title'] ?? ''));
        $instructor = trim((string)($_POST['instructor'] ?? '')) ?: null;
        $status     = (string)($_POST['status'] ?? 'verified');
        $note       = trim((string)($_POST['note'] ?? '')) ?: null;

        if ($room_id <= 0 || !room_exists($room_id)) $errors[] = 'Please select a valid hall / classroom.';
        if ($title === '') $errors[] = 'The program title cannot be empty.';
        if (!in_array($kind, ['weekly', 'event'], true)) $errors[] = 'Invalid program type.';
        if (!in_array($status, ['verified', 'review', 'cancelled'], true)) $errors[] = 'Invalid status.';

        if ($kind === 'weekly' && ($weekday === null || $weekday < 1 || $weekday > 7)) {
            $errors[] = 'Please select a day for the weekly program.';
        }
        if ($kind === 'event' && empty($start_date)) {
            $errors[] = 'A start date is required for a special event.';
        }
        if (($start_date !== null && !valid_date($start_date)) || ($end_date !== null && !valid_date($end_date))) {
            $errors[] = 'Enter the dates in a valid format.';
        } elseif ($start_date !== null && $end_date !== null && $end_date < $start_date) {
            $errors[] = 'The end date cannot be before the start date.';
        }
        if (($start_time === null) !== ($end_time === null)) {
            $errors[] = 'Enter the start and end time together (or leave both blank).';
        } elseif ($start_time !== null && (!valid_time($start_time) || !valid_time($end_time))) {
            $errors[] = 'Enter the times in a valid format (HH:MM).';
        } elseif ($start_time !== null && $end_time <= $start_time) {
            $errors[] = 'The end time must be after the start time.';
        }
        if (mb_strlen($title) > 150) $errors[] = 'The program title can be at most 150 characters.';
        if ($instructor !== null && mb_strlen($instructor) > 100) $errors[] = 'The instructor name can be at most 100 characters.';
        if ($note !== null && mb_strlen($note) > 255) $errors[] = 'The note can be at most 255 characters.';

        // A special event has no weekday; with an empty end date it is a one-day event
        if ($kind === 'event') {
            $weekday = null;
            $end_date = $end_date ?? $start_date;
        }

        if (empty($errors)) {
            if ($id > 0) {
                // Update
                $st = db()->prepare("UPDATE schedule SET room_id=?, kind=?, weekday=?, start_date=?, end_date=?, start_time=?, end_time=?, title=?, instructor=?, status=?, note=? WHERE id=?");
                $st->execute([$room_id, $kind, $weekday, $start_date, $end_date, $start_time, $end_time, $title, $instructor, $status, $note, $id]);
                audit('schedule_edit', 'schedule', ['id' => $id, 'title' => $title, 'room_id' => $room_id]);
                $success = 'Program record updated successfully.';
            } else {
                // Add new
                $st = db()->prepare("INSERT INTO schedule (room_id, kind, weekday, start_date, end_date, start_time, end_time, title, instructor, status, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $st->execute([$room_id, $kind, $weekday, $start_date, $end_date, $start_time, $end_time, $title, $instructor, $status, $note, $_SESSION['uid']]);
                $id = (int)db()->lastInsertId();
                audit('schedule_add', 'schedule', ['title' => $title, 'room_id' => $room_id, 'kind' => $kind]);
                $success = 'New program record added successfully.';
            }

            // Saving is not blocked, but clashes in the next year are shown right away
            try {
                foreach (find_conflicts(db(), new DateTimeImmutable('today'), new DateTimeImmutable('today +1 year')) as $c) {
                    if ((int)$c['a']['id'] !== $id && (int)$c['b']['id'] !== $id) continue;
                    $other = ((int)$c['a']['id'] === $id) ? $c['b'] : $c['a'];
                    $warnings[] = t('%s: with «%s» on %s (%s days, first %s)', t(($c['type'] === 'room') ? 'Hall conflict' : 'Instructor conflict'), $other['title'], $c['time'],
                        count($c['dates']), date('d.m.Y', strtotime($c['dates'][0])));
                }
            } catch (\Throwable $t) {}
        }
    }
}

// ── Filtreleme ──
$filterRoom = !empty($_GET['room']) ? (int)$_GET['room'] : 0;
$filterKind = !empty($_GET['kind']) ? (string)$_GET['kind'] : '';

$query = "SELECT s.*, r.name AS room_name FROM schedule s JOIN rooms r ON r.id = s.room_id WHERE 1=1";
$params = [];
if ($filterRoom > 0) {
    $query .= " AND s.room_id = ?";
    $params[] = $filterRoom;
}
if ($filterKind !== '' && in_array($filterKind, ['weekly', 'event'], true)) {
    $query .= " AND s.kind = ?";
    $params[] = $filterKind;
}
$query .= " ORDER BY r.sort_no ASC, s.weekday ASC, s.start_date ASC, s.start_time ASC";

$stmt = db()->prepare($query);
$stmt->execute($params);
$items = $stmt->fetchAll();

// List of all saved teachers (for autocomplete)
$allInstructors = db()->query("SELECT DISTINCT instructor FROM schedule WHERE instructor IS NOT NULL AND instructor <> '' ORDER BY instructor ASC")->fetchAll(PDO::FETCH_COLUMN);

page_head('Program & Event Management', 'schedule_edit');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Program &amp; Event Management</h1>
        <div class="page-subtitle">Classes, weekly courses and special hall bookings</div>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <?php if ($canAdd): ?>
        <button class="btn btn-primary" type="button" id="openAddWeeklyBtn">
            + Add weekly class
        </button>
        <button class="btn btn-secondary" type="button" id="openAddEventBtn">
            + One-time event
        </button>
        <?php endif ?>
        <?php if (can_manage_rooms()): ?>
        <a href="rooms.php" class="btn btn-secondary">
            Halls
        </a>
        <?php endif ?>
    </div>
</div>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<?php foreach ($warnings as $w): ?>
    <div class="alert alert-error">⚠️ <?= e(t($w)) ?></div>
<?php endforeach ?>

<!-- Filter bar -->
<div class="se-filter">
    <form method="get" class="se-filter-form">
        <div class="se-filter-room">
            <select class="form-select" name="room" aria-label="Hall" onchange="this.form.submit()">
                <option value="0">All Halls / Classrooms</option>
                <?php foreach ($rooms as $rm): ?>
                    <option value="<?= (int)$rm['id'] ?>" <?= ($filterRoom === (int)$rm['id']) ? 'selected' : '' ?>>
                        <?= e($rm['name']) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>
        <div class="se-filter-kind">
            <select class="form-select" name="kind" aria-label="Program type" onchange="this.form.submit()">
                <option value="">All Program Types</option>
                <option value="weekly" <?= ($filterKind === 'weekly') ? 'selected' : '' ?>>Regular Weekly Courses</option>
                <option value="event" <?= ($filterKind === 'event') ? 'selected' : '' ?>>Special Event / Booking</option>
            </select>
        </div>
        <?php if ($filterRoom > 0 || $filterKind !== ''): ?>
            <a class="btn btn-secondary" href="schedule_edit.php">Clear Filter</a>
        <?php endif ?>
    </form>
</div>

<!-- List table -->
<div class="card" style="padding: 0; overflow: hidden;">
    <div class="table-responsive">
        <table class="se-table">
            <thead>
                <tr>
                    <th>Hall</th>
                    <th>Type</th>
                    <th>Time / Day</th>
                    <th>Time</th>
                    <th>Program Title</th>
                    <th>Instructor / Person in Charge</th>
                    <th>Status</th>
                    <th style="text-align: right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($items)): ?>
                    <tr>
                        <td colspan="8" style="text-align: center; padding: 32px; color: var(--text-secondary);">
                            No programs found.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($items as $it): 
                        $timeStr = $it['start_time'] ? substr($it['start_time'], 0, 5) . ' – ' . ($it['end_time'] ? substr($it['end_time'], 0, 5) : '…') : '-';
                        $datesStr = '';
                        if (!empty($it['start_date']) || !empty($it['end_date'])) {
                            $datesStr = (!empty($it['start_date']) ? date('d.m.Y', strtotime($it['start_date'])) : '') . ' – ' . (!empty($it['end_date']) ? date('d.m.Y', strtotime($it['end_date'])) : '');
                        }
                    ?>
                        <tr>
                            <td data-label="Hall"><strong><?= e($it['room_name']) ?></strong></td>
                            <td data-label="Type">
                                <?php if ($it['kind'] === 'weekly'): ?>
                                    <span class="chip chip-blue chip-sm">Weekly</span>
                                <?php else: ?>
                                    <span class="chip chip-green chip-sm">Special Event</span>
                                <?php endif ?>
                            </td>
                            <td data-label="Day / Date">
                                <?php if ($it['kind'] === 'weekly'): ?>
                                    <strong><?= !empty($it['weekday']) ? LONG[$it['weekday']] : '-' ?></strong>
                                    <?php if ($datesStr): ?>
                                        <div style="font-size: 11px; color: var(--text-tertiary);"><?= e($datesStr) ?></div>
                                    <?php endif ?>
                                <?php else: ?>
                                    <strong><?= e($datesStr ?: t('Not specified')) ?></strong>
                                <?php endif ?>
                            </td>
                            <td data-label="Time"><span style="font-weight: 600; color: var(--primary);"><?= e($timeStr) ?></span></td>
                            <td data-label="Program"><strong><?= e($it['title']) ?></strong></td>
                            <td data-label="Instructor"><?= e($it['instructor'] ?? '-') ?></td>
                            <td data-label="Status">
                                <?php if ($it['status'] === 'verified'): ?>
                                    <span class="chip chip-green chip-sm">Approved</span>
                                <?php elseif ($it['status'] === 'review'): ?>
                                    <span class="chip chip-yellow chip-sm">Awaiting Confirmation</span>
                                <?php else: ?>
                                    <span class="chip chip-red chip-sm">Cancelled</span>
                                <?php endif ?>
                            </td>
                            <td class="se-actions" style="text-align: right; white-space: nowrap;">
                                <?php if ($canEdit): ?>
                                <button 
                                    type="button" 
                                    class="btn btn-secondary btn-sm edit-record-btn"
                                    data-id="<?= (int)$it['id'] ?>"
                                    data-json="<?= e(json_encode($it)) ?>"
                                >
                                    Edit
                                </button>
                                <?php endif ?>
                                <?php if ($canDel): ?>
                                <form method="post" style="display: inline-block; margin-left: 4px;" onsubmit="return confirm('Are you sure you want to delete the record «<?= e($it['title']) ?>»?');">
                                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="delete">
                                    <input type="hidden" name="id" value="<?= (int)$it['id'] ?>">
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

<!-- ── Add & edit dialog ── -->
<div class="modal-backdrop" id="scheduleModal">
    <div class="modal-box" style="max-width: 600px;">
        <div class="modal-header">
            <h3 class="modal-title" id="formModalTitle">Add New Class / Event</h3>
            <button class="modal-close-btn" type="button" id="closeScheduleModal">&times;</button>
        </div>
        <form method="post" id="scheduleForm">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" id="field_id" value="0">

            <div class="modal-body">
                <div class="se-seg" role="group" aria-label="Program type">
                    <button type="button" class="se-seg-btn" data-kind="weekly">Repeats every week</button>
                    <button type="button" class="se-seg-btn" data-kind="event">One-time event</button>
                </div>
                <select class="se-hidden" id="field_kind" name="kind" required tabindex="-1" aria-hidden="true">
                    <option value="weekly">Weekly</option>
                    <option value="event">Event</option>
                </select>

                <div class="form-group">
                    <label class="form-label" for="field_title">Program name *</label>
                    <input type="text" class="form-control" id="field_title" name="title" placeholder="E.g. Oil Painting Workshop or Theatre Show" required>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_room_id">Hall / Classroom *</label>
                        <select class="form-select" id="field_room_id" name="room_id" required>
                            <?php foreach ($rooms as $rm): ?>
                                <option value="<?= (int)$rm['id'] ?>"><?= e($rm['name']) ?></option>
                            <?php endforeach ?>
                        </select>
                    </div>

                </div>

                <div class="se-section-title">When?</div>
                <div class="form-group" id="group_weekday">
                    <label class="form-label" for="field_weekday">Day of the Week *</label>
                    <select class="form-select" id="field_weekday" name="weekday">
                        <?php foreach (LONG as $num => $dayName): ?>
                            <option value="<?= $num ?>"><?= e($dayName) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_start_date">
                            Start Date <span id="label_date_opt" style="font-weight: normal; color: var(--text-tertiary);">(Optional)</span>
                        </label>
                        <input type="date" class="form-control" id="field_start_date" name="start_date">
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="field_end_date">
                            End Date <span id="label_date_opt2" style="font-weight: normal; color: var(--text-tertiary);">(Optional)</span>
                        </label>
                        <input type="date" class="form-control" id="field_end_date" name="end_date">
                    </div>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_start_time">Start Time *</label>
                        <input type="time" class="form-control" id="field_start_time" name="start_time" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="field_end_time">End Time *</label>
                        <input type="time" class="form-control" id="field_end_time" name="end_time" required>
                    </div>
                </div>


                <div class="se-section-title">Details</div>
                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="field_instructor">Instructor name (optional)</label>
                        <input type="text" class="form-control" id="field_instructor" name="instructor" list="instructorList" placeholder="E.g. Anna, John...">
                        <datalist id="instructorList">
                            <?php foreach ($allInstructors as $inst): ?>
                                <option value="<?= e($inst) ?>">
                            <?php endforeach ?>
                        </datalist>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="field_status">Status</label>
                        <select class="form-select" id="field_status" name="status">
                            <option value="verified">Approved (Confirmed)</option>
                            <option value="review">Awaiting Confirmation (Draft)</option>
                            <option value="cancelled">Cancelled</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="field_note">Description / Special Note</label>
                    <textarea class="form-control" id="field_note" name="note" rows="2" placeholder="E.g. We will arrive half an hour early to prepare the stage."></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelSchedule">Cancel</button>
                <button type="submit" class="btn btn-primary" id="btnSaveSchedule">Save</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const sModal = document.getElementById('scheduleModal');
    const openWeeklyBtn = document.getElementById('openAddWeeklyBtn');
    const openEventBtn = document.getElementById('openAddEventBtn');
    const closeBtn = document.getElementById('closeScheduleModal');
    const cancelBtn = document.getElementById('btnCancelSchedule');
    const form = document.getElementById('scheduleForm');
    const modalTitle = document.getElementById('formModalTitle');
    const kindSelect = document.getElementById('field_kind');
    const weekdayGroup = document.getElementById('group_weekday');

    function toggleKindFields() {
        document.querySelectorAll('.se-seg-btn').forEach(function (b) {
            b.classList.toggle('active', b.dataset.kind === kindSelect.value);
            b.setAttribute('aria-pressed', b.dataset.kind === kindSelect.value ? 'true' : 'false');
        });
        if (kindSelect.value === 'event') {
            weekdayGroup.style.display = 'none';
            document.getElementById('label_date_opt').textContent = T('(Required)');
            document.getElementById('field_start_date').required = true;
        } else {
            weekdayGroup.style.display = 'block';
            document.getElementById('label_date_opt').textContent = T('(Optional)');
            document.getElementById('field_start_date').required = false;
        }
    }
    kindSelect.addEventListener('change', toggleKindFields);
    const segBtns = document.querySelectorAll('.se-seg-btn');
    segBtns.forEach(function (b) {
        b.addEventListener('click', function () { kindSelect.value = b.dataset.kind; toggleKindFields(); });
    });

    function openModal() {
        sModal.classList.add('show');
    }
    function closeModal() {
        sModal.classList.remove('show');
    }

    function openNewWeekly() {
        form.reset();
        document.getElementById('field_id').value = '0';
        kindSelect.value = 'weekly';
        modalTitle.textContent = T('Add New Weekly Class / Course');
        toggleKindFields();
        openModal();
    }

    function openNewEvent() {
        form.reset();
        document.getElementById('field_id').value = '0';
        kindSelect.value = 'event';
        modalTitle.textContent = T('Add New Special Event / Hall Booking');
        toggleKindFields();
        openModal();
    }

    if (openWeeklyBtn) openWeeklyBtn.addEventListener('click', openNewWeekly);
    if (openEventBtn) openEventBtn.addEventListener('click', openNewEvent);

    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);

    // Edit buttons
    document.querySelectorAll('.edit-record-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const data = JSON.parse(btn.dataset.json);
            document.getElementById('field_id').value = data.id;
            document.getElementById('field_room_id').value = data.room_id;
            document.getElementById('field_kind').value = data.kind;
            document.getElementById('field_weekday').value = data.weekday || '1';
            document.getElementById('field_start_date').value = data.start_date || '';
            document.getElementById('field_end_date').value = data.end_date || '';
            document.getElementById('field_start_time').value = data.start_time ? data.start_time.substring(0, 5) : '';
            document.getElementById('field_end_time').value = data.end_time ? data.end_time.substring(0, 5) : '';
            document.getElementById('field_title').value = data.title || '';
            document.getElementById('field_instructor').value = data.instructor || '';
            document.getElementById('field_status').value = data.status || 'verified';
            document.getElementById('field_note').value = data.note || '';

            modalTitle.textContent = T('Edit Program:') + ' ' + data.title;
            toggleKindFields();
            openModal();
        });
    });

    // URL Parametreleri (?add=weekly, ?add=event, ?edit=12)
    const urlParams = new URLSearchParams(window.location.search);
    if (openWeeklyBtn && urlParams.get('add') === 'event') {
        openNewEvent();
    } else if (openWeeklyBtn && urlParams.has('add')) {
        openNewWeekly();
    } else if (urlParams.has('edit')) {
        const editId = urlParams.get('edit');
        const targetBtn = document.querySelector(`.edit-record-btn[data-id="${editId}"]`);
        if (targetBtn) {
            targetBtn.click();
        }
    }
});
</script>

<?php page_foot(); ?>
