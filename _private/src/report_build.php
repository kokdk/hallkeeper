<?php
declare(strict_types=1);

require_once __DIR__ . '/xlsx.php';
require_once __DIR__ . '/sync_service.php';
require_once __DIR__ . '/conflicts.php';

/** Must a report wait for an administrator? Site-wide switch on the Permissions page; a user can be let through by a permission. */
function report_needs_approval(): bool {
    if (get_setting('report_approval', '1') !== '1') return false;
    return is_room_owner() || !can('reports', 'direct'); // the owner has every permission, so only the site switch counts for them
}

/** Password of a report nobody approves by hand. Letters and digits that are easy to mix up are left out. */
function report_random_password(): string {
    $abc = '23456789abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ';
    $pw = '';
    for ($i = 0; $i < 12; $i++) $pw .= $abc[random_int(0, strlen($abc) - 1)];
    return $pw;
}

/**
 * Builds the password-protected Excel file of a pending request, files it and tells the person who asked.
 * Returns an error text, or '' when the report is ready. $direct: ready without an approval.
 */
function report_build(int $reportId, string $password, bool $direct = false): string {
    $uid = (int)$_SESSION['uid'];
    $rooms = db()->query("SELECT * FROM rooms ORDER BY sort_no ASC")->fetchAll();
    $repSt = db()->prepare("SELECT r.*, u.username, u.email FROM reports r JOIN users u ON u.id = r.requested_by WHERE r.id = ?");
    $repSt->execute([$reportId]);
    $rep = $repSt->fetch();
    if (!$rep) return 'Report not found.';
    if ($rep['status'] !== 'pending') return 'This report request has already been processed.';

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

    $storageDir = dirname(__DIR__) . '/storage/reports/';
    $destPath = $storageDir . $storedName;

    if (!create_protected_report_file($xlsxBinary, $password, $destPath, $fileError)) {
        error_log('report #' . $reportId . ' file not saved: ' . $fileError);
        append_general_log('REPORT_ERROR', $_SESSION['username'] ?? 'admin', "The report file could not be saved (#{$reportId})", ['reason' => (string)$fileError]);
        return 'An error occurred while saving the report file.';
    }
    // If two approvals arrive at once, only the first one counts
    $upSt = db()->prepare("UPDATE reports SET status='ready', file_password=?, file_token=?, file_name=?, processed_by=?, processed_at=NOW() WHERE id=? AND status='pending'");
    $upSt->execute([encrypt_secret($password), $token, $storedName, $uid, $reportId]);
    if ($upSt->rowCount() === 0) {
        @unlink($destPath);
        return 'This report request has already been processed.';
    }

    // Filing & WebDAV sync
    $roomLabel = t('All Halls');
    foreach ($rooms as $rm) if ((int)$rm['id'] === (int)($rep['room_id'] ?? 0)) { $roomLabel = $rm['name']; break; }
    bundle_and_sync_report($reportId, $rep['username'] ?? 'user', $rep['date_from'], $rep['date_to'], $roomLabel, $xlsxBinary, $destPath, $password, $_SESSION['username'] ?? 'admin');

    if (!$direct) add_notification((int)$rep['requested_by'], 'report_ready', $reportId, "Your report «{$reportName}» is ready. The file password is on the Reports page.");
    audit($direct ? 'report_direct' : 'report_approved', 'reports', ['report_id' => $reportId, 'file' => $storedName]);
    return '';
}
