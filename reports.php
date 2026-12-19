<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/xlsx.php';
require __DIR__ . '/_private/src/sync_service.php';
require __DIR__ . '/_private/src/conflicts.php';

secure_start();
require_login();   // reports include downloads/exports: never open to visitors
require_view('reports');

$uid = (int)$_SESSION['uid'];
$role = $_SESSION['role'] ?? 'editor';
$isAdmin = ($role === 'admin');
$canApprove = can('reports', 'edit');

// Mark the notifications as read
mark_notifications_read($uid, ['report_request', 'report_ready', 'report_rejected']);

$rooms = db()->query("SELECT * FROM rooms ORDER BY sort_no ASC")->fetchAll();
$success = '';
$errors = [];
$action = $_POST['action'] ?? '';

// ── POST ACTIONS ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // 1. Request a new report (user / editor)
    if ($action === 'request_report') {
        require_can('reports', 'add');
        $room_id   = !empty($_POST['room_id']) ? (int)$_POST['room_id'] : null;
        $date_from = trim((string)($_POST['date_from'] ?? ''));
        $date_to   = trim((string)($_POST['date_to'] ?? ''));
        $note      = trim((string)($_POST['note'] ?? ''));

        if ($date_from === '' || $date_to === '') {
            $errors[] = 'Please enter both the start and end dates.';
        } elseif (!valid_date($date_from) || !valid_date($date_to)) {
            $errors[] = 'Enter the dates in a valid format.';
        } elseif ($date_from > $date_to) {
            $errors[] = 'The start date cannot be after the end date.';
        } elseif ((new DateTimeImmutable($date_from))->diff(new DateTimeImmutable($date_to))->days > 366) {
            $errors[] = 'The report range can be at most 1 years.';
        } elseif ($room_id !== null && !room_exists($room_id)) {
            $errors[] = 'The selected hall was not found.';
        } elseif (mb_strlen($note) > 500) {
            $errors[] = 'The note can be at most 500 characters.';
        } else {
            // A double tap sends two requests at once: lock per user and never open the same pending request twice
            db()->query("SELECT GET_LOCK(CONCAT('report_request_', " . $uid . "), 5)");
            $dupSt = db()->prepare("SELECT id FROM reports WHERE requested_by = ? AND status = 'pending' AND room_id <=> ? AND date_from = ? AND date_to = ? LIMIT 1");
            $dupSt->execute([$uid, $room_id, $date_from, $date_to]);
            $dupId = $dupSt->fetchColumn();
        }
        if (!$errors && $dupId !== false) {
            db()->query("SELECT RELEASE_LOCK(CONCAT('report_request_', " . $uid . "))");
            $errors[] = 'You already have a pending request for this hall and date range.';
        } elseif (!$errors) {
            $st = db()->prepare("INSERT INTO reports (requested_by, room_id, date_from, date_to, status, note) VALUES (?, ?, ?, ?, 'pending', ?)");
            $st->execute([$uid, $room_id, $date_from, $date_to, $note ?: null]);
            $reportId = (int)db()->lastInsertId();
            db()->query("SELECT RELEASE_LOCK(CONCAT('report_request_', " . $uid . "))");

            $roomName = t('All Halls');
            if ($room_id) {
                foreach ($rooms as $rm) {
                    if ((int)$rm['id'] === $room_id) { $roomName = $rm['name']; break; }
                }
            }

            // Notify the admins
            $uname = $_SESSION['username'] ?? 'A user';
            notify_all_admins('report_request', $reportId, "New report request: {$uname} asked for «{$roomName}» ({$date_from} — {$date_to}).");
            audit('report_request', 'reports', ['report_id' => $reportId, 'room' => $roomName, 'from' => $date_from, 'to' => $date_to]);

            // Write to GeneralLog.txt
            append_general_log('REPORT_REQUEST', $uname, "Report requested: «{$roomName}» ({$date_from} — {$date_to})", ['report_id' => $reportId]);

            $success = 'Your report request was sent to the administrator. Its status will stay «In Progress» until it is approved and encrypted.';
        }
    }

    // 2. Approve the report, set the Excel password and sync to WebDAV (admin only)
    if ($action === 'approve_report' && $canApprove) {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $password = trim((string)($_POST['file_password'] ?? ''));

        if ($reportId <= 0) {
            $errors[] = 'Invalid report ID.';
        } elseif (strlen($password) < 4) {
            $errors[] = 'You must set a password of at least 4 characters to protect the Excel file.';
        } elseif (strlen($password) > 40) {
            // The encrypted form must fit the file_password VARCHAR(100) column
            $errors[] = 'The file password can be at most 40 characters.';
        } else {
            // Fetch the report details
            $repSt = db()->prepare("SELECT r.*, u.username, u.email FROM reports r JOIN users u ON u.id = r.requested_by WHERE r.id = ?");
            $repSt->execute([$reportId]);
            $rep = $repSt->fetch();

            if (!$rep) {
                $errors[] = 'Report not found.';
            } elseif ($rep['status'] !== 'pending') {
                $errors[] = 'This report request has already been processed.';
            } else {
                // 1. Collect the data: every class/event day in the requested date range (one-day changes included)
                $roomSort = [];
                foreach ($rooms as $rm) $roomSort[(int)$rm['id']] = (int)$rm['sort_no'];
                $scheduleRows = [];
                foreach (schedule_occurrences(db(), new DateTimeImmutable($rep['date_from']), new DateTimeImmutable($rep['date_to'])) as $o) {
                    if (!empty($rep['room_id']) && (int)$o['room_id'] !== (int)$rep['room_id']) continue;
                    $scheduleRows[] = $o;
                }
                usort($scheduleRows, fn($a, $b) => [$a['date'], $roomSort[(int)$a['room_id']] ?? 0, (string)$a['start_time']] <=> [$b['date'], $roomSort[(int)$b['room_id']] ?? 0, (string)$b['start_time']]);

                // 2. Prepare the Excel sheet
                $xlsx = new SimpleXlsx();
                $headers = [
                    'ID',
                    'Hall / Classroom',
                    'Program Type',
                    'Date',
                    'Start Time',
                    'End Time',
                    'Class / Event Title',
                    'Instructor / Person in Charge',
                    'Status',
                    'Description / Note'
                ];
                $headers = array_map('t', $headers);

                $excelRows = [];
                foreach ($scheduleRows as $row) {
                    $kindText = t(($row['kind'] === 'weekly') ? 'Regular Weekly' : 'Special Event');
                    $dayOrDate = date('d.m.Y', strtotime($row['date'])) . ' ' . (LONG[(int)date('N', strtotime($row['date']))] ?? '');

                    $statusText = t(($row['status'] === 'verified') ? 'Approved' : (($row['status'] === 'review') ? 'Awaiting Confirmation' : 'Cancelled'));
                    if (!empty($row['is_cancelled_today'])) {
                        $statusText = t('Cancelled this day (%s)', (string)$row['override_reason']);
                    } elseif (!empty($row['is_relocated_today'])) {
                        $statusText .= ' / ' . t('Temporary change') . (!empty($row['original_room_name']) ? ' ' . t('(main hall: %s)', $row['original_room_name']) : '');
                    }

                    $excelRows[] = [
                        $row['id'],
                        $row['room'],
                        $kindText,
                        $dayOrDate,
                        $row['start_time'] ? substr($row['start_time'], 0, 5) : '',
                        $row['end_time'] ? substr($row['end_time'], 0, 5) : '',
                        $row['title'],
                        $row['instructor'] ?? '',
                        $statusText,
                        $row['note'] ?? ''
                    ];
                }

                $sheetTitle = t('Hall Event Report') . ' #' . $reportId; // the number lets report_verify.php find the original
                $xlsx->addSheet($sheetTitle, $headers, $excelRows);
                $xlsxBinary = $xlsx->generate();

                // 3. Save the password-protected Excel file
                $token = bin2hex(random_bytes(24));
                $safeRoom = !empty($rep['room_id']) ? 'hall_' . $rep['room_id'] : 'all_halls';
                $reportName = "event_report_{$safeRoom}_{$rep['date_from']}_{$rep['date_to']}.xlsx";
                $storedName = "report_{$token}.xlsx";

                $storageDir = __DIR__ . '/_private/storage/reports/';
                $destPath = $storageDir . $storedName;

                if (create_protected_report_file($xlsxBinary, $password, $destPath, $fileError)) {
                    // Update the report table
                    // If two approvals arrive at once, only the first one counts
                    $upSt = db()->prepare("UPDATE reports SET status='ready', file_password=?, file_token=?, file_name=?, processed_by=?, processed_at=NOW() WHERE id=? AND status='pending'");
                    $upSt->execute([encrypt_secret($password), $token, $storedName, $uid, $reportId]);
                    if ($upSt->rowCount() === 0) {
                        @unlink($destPath);
                        $errors[] = 'This report request has already been processed.';
                    } else {

                    // 4. Filing & WebDAV sync
                    $roomLabel = t('All Halls');
                    if (!empty($rep['room_id'])) {
                        foreach ($rooms as $rm) {
                            if ((int)$rm['id'] === (int)$rep['room_id']) { $roomLabel = $rm['name']; break; }
                        }
                    }
                    $adminUname = $_SESSION['username'] ?? 'admin';
                    bundle_and_sync_report(
                        $reportId,
                        $rep['username'] ?? 'user',
                        $rep['date_from'],
                        $rep['date_to'],
                        $roomLabel,
                        $xlsxBinary,
                        $destPath,
                        $password,
                        $adminUname
                    );

                    // Notify the user who requested it
                    add_notification((int)$rep['requested_by'], 'report_ready', $reportId, "«{$reportName}» was approved and is ready. The file password is on the Reports page.");
                    audit('report_approved', 'reports', ['report_id' => $reportId, 'file' => $storedName]);

                    $success = "The report was created, encrypted, filed and sent to the WebDAV service successfully.";
                    }
                } else {
                    error_log('report #' . $reportId . ' file not saved: ' . $fileError);
                    append_general_log('REPORT_ERROR', $_SESSION['username'] ?? 'admin', "The report file could not be saved (#{$reportId})", ['reason' => (string)$fileError]);
                    $errors[] = 'An error occurred while saving the report file.';
                }
            }
        }
    }

    // 3. Reject the report (admin only)
    if ($action === 'reject_report' && $canApprove) {
        $reportId = (int)($_POST['report_id'] ?? 0);
        $reason = trim((string)($_POST['admin_note'] ?? ''));

        if ($reportId > 0) {
            $repSt = db()->prepare("SELECT requested_by FROM reports WHERE id=?");
            $repSt->execute([$reportId]);
            $rep = $repSt->fetch();

            // Only a pending request can be rejected (so a ready report keeps its state)
            $rejSt = db()->prepare("UPDATE reports SET status='rejected', admin_note=?, processed_by=?, processed_at=NOW() WHERE id=? AND status='pending'");
            $rejSt->execute([$reason !== '' ? mb_substr($reason, 0, 500) : null, $uid, $reportId]);

            if ($rejSt->rowCount() === 0) {
                $errors[] = 'This report request has already been processed or was not found.';
            } else {
                if ($rep) {
                    add_notification((int)$rep['requested_by'], 'report_rejected', $reportId, "Your report request was rejected." . ($reason ? " Description: {$reason}" : ''));
                }
                audit('report_rejected', 'reports', ['report_id' => $reportId, 'reason' => $reason]);
                append_general_log('REPORT_REJECTED', $_SESSION['username'] ?? 'admin', "Report request rejected (#{$reportId})", ['reason' => $reason]);
                $success = 'Report request rejected.';
            }
        }
    }
}

// ── List the reports ──
if ($isAdmin || $canApprove) {
    $reports = db()->query("SELECT r.*, u.username AS req_user, rm.name AS room_name, p.username AS proc_user FROM reports r JOIN users u ON u.id = r.requested_by LEFT JOIN rooms rm ON rm.id = r.room_id LEFT JOIN users p ON p.id = r.processed_by ORDER BY r.id DESC")->fetchAll();
} else {
    $st = db()->prepare("SELECT r.*, u.username AS req_user, rm.name AS room_name, p.username AS proc_user FROM reports r JOIN users u ON u.id = r.requested_by LEFT JOIN rooms rm ON rm.id = r.room_id LEFT JOIN users p ON p.id = r.processed_by WHERE r.requested_by = ? ORDER BY r.id DESC");
    $st->execute([$uid]);
    $reports = $st->fetchAll();
}

$dav = new WebDavClient();
$davStatus = $dav->isEnabled();

page_head('Reports', 'reports');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Reports &amp; Exports</h1>
        <div class="page-subtitle">Monthly schedule exports and Excel archive</div>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <?php if (can('logs', 'view')): ?>
            <a class="btn btn-secondary" href="view_logs.php">
                📜 View Log
            </a>
        <?php endif ?>
        <a class="btn btn-secondary" href="report_verify.php">
            ✓ Verify Report
        </a>
        <?php if (can('reports', 'add')): ?>
        <button class="btn btn-primary" type="button" id="openReqModalBtn">
            + New Report Request
        </button>
        <?php endif ?>
    </div>
</div>

<?php if (can('webdav', 'view')): ?>
    <div class="card" style="padding: 12px 16px; margin-bottom: 20px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; background: var(--surface-variant);">
        <div style="display: flex; align-items: center; gap: 8px; font-size: 13px;">
            <span>🌐 <strong>WebDAV Sync Status:</strong></span>
            <?php if ($davStatus): ?>
                <span class="chip chip-green chip-sm">Active (Automatic Sync On)</span>
            <?php else: ?>
                <span class="chip chip-yellow chip-sm">Inactive (Files are kept in the local /logs/ folder)</span>
            <?php endif ?>
        </div>
        <span style="font-size: 12px; color: var(--text-tertiary);">
            Configuration: <code>_private/config.php</code>
        </span>
    </div>
<?php endif ?>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<!-- ── Report list ── -->
<div class="card" style="padding: 0; overflow: hidden;">
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Requested by</th>
                    <th>Hall</th>
                    <th>Date Range</th>
                    <th>Status</th>
                    <th>File Password</th>
                    <th>Request Time</th>
                    <th style="text-align: right;">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($reports)): ?>
                    <tr>
                        <td colspan="8" style="text-align: center; padding: 36px; color: var(--text-secondary);">
                            There are no report requests yet.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($reports as $rp): ?>
                        <tr>
                            <td>#<?= (int)$rp['id'] ?></td>
                            <td><strong><?= e($rp['req_user']) ?></strong></td>
                            <td><?= !empty($rp['room_name']) ? e($rp['room_name']) : '<em>All Halls</em>' ?></td>
                            <td><?= date('d.m.Y', strtotime($rp['date_from'])) ?> — <?= date('d.m.Y', strtotime($rp['date_to'])) ?></td>
                            <td>
                                <?php if ($rp['status'] === 'pending'): ?>
                                    <span class="chip chip-yellow">⏳ In Progress</span>
                                <?php elseif ($rp['status'] === 'ready'): ?>
                                    <span class="chip chip-green">✓ Downloadable &amp; Archived</span>
                                <?php elseif ($rp['status'] === 'rejected'): ?>
                                    <span class="chip chip-red">✕ Rejected</span>
                                <?php else: ?>
                                    <span class="chip chip-grey"><?= e($rp['status']) ?></span>
                                <?php endif ?>
                            </td>
                            <td>
                                <?php $filePw = ($rp['status'] === 'ready') ? decrypt_secret($rp['file_password'] ?? null) : ''; ?>
                                <?php if ($filePw !== ''): ?>
                                    <div style="display: flex; align-items: center; gap: 6px;">
                                        <code style="background: var(--surface-variant); padding: 2px 6px; border-radius: 4px; font-weight: bold; color: var(--primary);">
                                            <?= e($filePw) ?>
                                        </code>
                                    </div>
                                <?php else: ?>
                                    <span style="color: var(--text-tertiary);">-</span>
                                <?php endif ?>
                            </td>
                            <td style="font-size: 13px; color: var(--text-secondary);">
                                <?= date('d.m.Y H:i', strtotime($rp['requested_at'])) ?>
                            </td>
                            <td style="text-align: right; white-space: nowrap;">
                                <?php if ($rp['status'] === 'ready' && !empty($rp['file_token']) && ($isAdmin || (int)$rp['requested_by'] === $uid)): ?>
                                    <a class="btn btn-success btn-sm" href="report_download.php?id=<?= (int)$rp['id'] ?>&amp;token=<?= e($rp['file_token']) ?>">
                                        📥 Download Excel
                                    </a>
                                <?php elseif ($rp['status'] === 'pending' && $canApprove): ?>
                                    <button 
                                        type="button" 
                                        class="btn btn-primary btn-sm approve-btn"
                                        data-id="<?= (int)$rp['id'] ?>"
                                        data-title="<?= e((!empty($rp['room_name']) ? $rp['room_name'] : t('All Halls')) . ' (' . $rp['date_from'] . ' - ' . $rp['date_to'] . ')') ?>"
                                    >
                                        ✓ Approve &amp; Set Password
                                    </button>
                                    <button 
                                        type="button" 
                                        class="btn btn-danger btn-sm reject-btn"
                                        data-id="<?= (int)$rp['id'] ?>"
                                    >
                                        Reject
                                    </button>
                                <?php elseif ($rp['status'] === 'pending'): ?>
                                    <span style="font-size: 12px; color: var(--text-secondary); font-style: italic;">
                                        Awaiting Administrator Approval
                                    </span>
                                <?php elseif ($rp['status'] === 'rejected' && !empty($rp['admin_note'])): ?>
                                    <span style="font-size: 12px; color: var(--danger);" title="<?= e($rp['admin_note']) ?>">
                                        Reason: <?= e(mb_strimwidth($rp['admin_note'], 0, 20, '...')) ?>
                                    </span>
                                <?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                <?php endif ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (can('reports', 'add')): ?>
<!-- ── Dialog 1: Report request form (user) ── -->
<div class="modal-backdrop" id="reqModal">
    <div class="modal-box">
        <div class="modal-header">
            <h3 class="modal-title">Request a New Excel Report</h3>
            <button class="modal-close-btn" type="button" id="closeReqModal">&times;</button>
        </div>
        <form method="post" data-once>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="request_report">

            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label" for="req_room">Hall / Classroom Selection *</label>
                    <select class="form-select" id="req_room" name="room_id">
                        <option value="">All Halls and Classrooms</option>
                        <?php foreach ($rooms as $rm): ?>
                            <option value="<?= (int)$rm['id'] ?>"><?= e($rm['name']) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="req_date_from">Start Date *</label>
                        <input type="date" class="form-control" id="req_date_from" name="date_from" value="<?= date('Y-m-01') ?>" required>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="req_date_to">End Date *</label>
                        <input type="date" class="form-control" id="req_date_to" name="date_to" value="<?= date('Y-m-t') ?>" required>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="req_note">Request Note / Reason (Optional)</label>
                    <textarea class="form-control" id="req_note" name="note" rows="2" placeholder="E.g. Export for the end-of-month arts committee meeting."></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelReq">Cancel</button>
                <button type="submit" class="btn btn-primary">Send Request</button>
            </div>
        </form>
    </div>
</div>

<?php endif ?>

<?php if ($canApprove): ?>
<!-- ── Dialog 2: Admin sets the password and approves ── -->
<div class="modal-backdrop" id="approveModal">
    <div class="modal-box">
        <div class="modal-header">
            <h3 class="modal-title">Approve, Encrypt &amp; Send Report to WebDAV</h3>
            <button class="modal-close-btn" type="button" id="closeApproveModal">&times;</button>
        </div>
        <form method="post" data-once>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="approve_report">
            <input type="hidden" name="report_id" id="approve_report_id" value="0">

            <div class="modal-body">
                <p style="margin-bottom: 16px; color: var(--text-secondary); font-size: 14px;">
                    Selected report: <strong id="approveReportInfo" style="color: var(--text-primary);">-</strong>
                </p>
                <div class="alert alert-info" style="font-size: 13px;">
                    ℹ️ The password you set is applied directly to the Excel file. The report is also saved in the <code>/logs/raporlar/{user}_{date}_{id}/</code> folder together with a log file and sent to the WebDAV server.
                </div>

                <div class="form-group">
                    <label class="form-label" for="file_password">Password for the Excel File * (At least 4 characters)</label>
                    <input 
                        type="text" 
                        class="form-control" 
                        id="file_password" 
                        name="file_password" 
                        placeholder="E.g. Hall2026! or 1234" 
                        minlength="4" 
                        maxlength="40" 
                        required
                    >
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelApprove">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Password, Generate &amp; Archive Report</button>
            </div>
        </form>
    </div>
</div>

<!-- ── Dialog 3: Admin rejects ── -->
<div class="modal-backdrop" id="rejectModal">
    <div class="modal-box">
        <div class="modal-header">
            <h3 class="modal-title">Reject Report Request</h3>
            <button class="modal-close-btn" type="button" id="closeRejectModal">&times;</button>
        </div>
        <form method="post" data-once>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="reject_report">
            <input type="hidden" name="report_id" id="reject_report_id" value="0">

            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label" for="reject_note">Rejection Reason / Description</label>
                    <textarea class="form-control" id="reject_note" name="admin_note" rows="3" placeholder="E.g. The requested date range is not available." required></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelReject">Cancel</button>
                <button type="submit" class="btn btn-danger">Reject Request</button>
            </div>
        </form>
    </div>
</div>

<?php endif ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // 1. Request dialog
    const reqModal = document.getElementById('reqModal');
    const openReqBtn = document.getElementById('openReqModalBtn');
    const closeReqBtn = document.getElementById('closeReqModal');
    const cancelReqBtn = document.getElementById('btnCancelReq');

    if (openReqBtn) openReqBtn.addEventListener('click', function () { reqModal.classList.add('show'); });
    if (closeReqBtn) closeReqBtn.addEventListener('click', function () { reqModal.classList.remove('show'); });
    if (cancelReqBtn) cancelReqBtn.addEventListener('click', function () { reqModal.classList.remove('show'); });

    // 2. Approve dialog
    const approveModal = document.getElementById('approveModal');
    const closeApproveBtn = document.getElementById('closeApproveModal');
    const cancelApproveBtn = document.getElementById('btnCancelApprove');

    document.querySelectorAll('.approve-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('approve_report_id').value = btn.dataset.id;
            document.getElementById('approveReportInfo').textContent = btn.dataset.title;
            document.getElementById('file_password').value = '';
            approveModal.classList.add('show');
        });
    });

    if (closeApproveBtn) closeApproveBtn.addEventListener('click', function () { approveModal.classList.remove('show'); });
    if (cancelApproveBtn) cancelApproveBtn.addEventListener('click', function () { approveModal.classList.remove('show'); });

    // 3. Reject dialog
    const rejectModal = document.getElementById('rejectModal');
    const closeRejectBtn = document.getElementById('closeRejectModal');
    const cancelRejectBtn = document.getElementById('btnCancelReject');

    document.querySelectorAll('.reject-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('reject_report_id').value = btn.dataset.id;
            rejectModal.classList.add('show');
        });
    });

    if (closeRejectBtn) closeRejectBtn.addEventListener('click', function () { rejectModal.classList.remove('show'); });
    if (cancelRejectBtn) cancelRejectBtn.addEventListener('click', function () { rejectModal.classList.remove('show'); });
});
</script>

<?php page_foot(); ?>
