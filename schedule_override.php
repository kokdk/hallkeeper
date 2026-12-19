<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/conflicts.php';

secure_start();
require_can('program', 'edit');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

csrf_check();

$action       = $_POST['action'] ?? 'save';
$scheduleId   = (int)($_POST['schedule_id'] ?? 0);
$overrideDate = trim((string)($_POST['override_date'] ?? date('Y-m-d')));
$redirectUrl  = trim((string)($_POST['redirect_url'] ?? 'index.php'));
$isAjax       = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

// Safe redirect URL check (only pages of this site; blocks CRLF and backslashes)
$redirectUrl = str_replace(["\r", "\n"], '', $redirectUrl);
if ($redirectUrl === '' || strpos($redirectUrl, '://') !== false || strpos($redirectUrl, '//') === 0 || strpos($redirectUrl, '\\') !== false) {
    $redirectUrl = 'index.php';
}

// Error/success message: JSON for AJAX, redirect + flash message for a normal form
function override_finish(bool $isAjax, string $redirectUrl, bool $ok, string $message, string $param): void {
    $message = t($message);
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($ok ? ['ok' => true] : ['ok' => false, 'error' => $message]);
        exit;
    }
    $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $message;
    $sep = (strpos($redirectUrl, '?') !== false) ? '&' : '?';
    header('Location: ' . $redirectUrl . $sep . $param);
    exit;
}

if ($scheduleId <= 0 || !valid_date($overrideDate)) {
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => t('Invalid program record or date selection.')]);
        exit;
    }
    header('Location: ' . $redirectUrl);
    exit;
}

// 1. Delete the one-day change / back to normal
if ($action === 'delete') {
    $ok = delete_schedule_override(db(), $scheduleId, $overrideDate);
    audit('override_delete', 'schedule', [
        'schedule_id'   => $scheduleId,
        'override_date' => $overrideDate
    ]);
    override_finish($isAjax, $redirectUrl, $ok, $ok ? 'The temporary change was removed; the program is back to normal.' : 'The temporary change could not be removed.', 'msg=override_deleted');
}

// 2. Save a one-day change (move or cancel)
$overrideAction = (string)($_POST['override_action'] ?? 'relocate');
if (!in_array($overrideAction, ['relocate', 'cancel'], true)) {
    $overrideAction = 'relocate';
}

$newRoomId    = !empty($_POST['new_room_id']) ? (int)$_POST['new_room_id'] : null;
$rawStartTime = trim((string)($_POST['new_start_time'] ?? ''));
$rawEndTime   = trim((string)($_POST['new_end_time'] ?? ''));

$newStartTime = null;
if ($rawStartTime !== '') {
    $newStartTime = (strlen($rawStartTime) === 5) ? ($rawStartTime . ':00') : $rawStartTime;
}
$newEndTime = null;
if ($rawEndTime !== '') {
    $newEndTime = (strlen($rawEndTime) === 5) ? ($rawEndTime . ':00') : $rawEndTime;
}
$reason       = mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255);

if (($newStartTime !== null && !valid_time($newStartTime)) || ($newEndTime !== null && !valid_time($newEndTime))) {
    override_finish($isAjax, $redirectUrl, false, 'Enter the times in a valid format (HH:MM).', 'err=time_format');
}

// The time range must make sense (start < end)
if ($overrideAction === 'relocate' && $newStartTime !== null && $newEndTime !== null && $newStartTime >= $newEndTime) {
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => t('The end time must be after the start time.')]);
        exit;
    }
    $_SESSION['flash_error'] = 'The end time must be after the start time.';
    $sep = (strpos($redirectUrl, '?') !== false) ? '&' : '?';
    header('Location: ' . $redirectUrl . $sep . 'err=time_range');
    exit;
}

// Fetch the original class
$schedStmt = db()->prepare("SELECT s.*, r.name AS current_room FROM schedule s JOIN rooms r ON r.id = s.room_id WHERE s.id = ?");
$schedStmt->execute([$scheduleId]);
$orig = $schedStmt->fetch();

if (!$orig) {
    override_finish($isAjax, $redirectUrl, false, 'Source program record not found.', 'err=not_found');
}

// Does the class really take place on that date? (e.g. no Thursday change for a Tuesday class)
$day = new DateTimeImmutable($overrideDate);
if (!entry_dates($orig, $day, $day)) {
    override_finish($isAjax, $redirectUrl, false, t('«%s» does not take place on %s. Please choose a date when the class takes place.', $orig['title'], date('d.m.Y', strtotime($overrideDate))), 'err=wrong_date');
}

if ($overrideAction === 'relocate') {
    if ($newRoomId === null || $newRoomId <= 0) {
        $newRoomId = (int)$orig['room_id'];
    }
    if ($newStartTime === null && !empty($orig['start_time'])) {
        $newStartTime = $orig['start_time'];
    }
    if ($newEndTime === null && !empty($orig['end_time'])) {
        $newEndTime = $orig['end_time'];
    }
    if ($newStartTime !== null && $newEndTime !== null && $newStartTime >= $newEndTime) {
        override_finish($isAjax, $redirectUrl, false, 'The end time must be after the start time.', 'err=time_range');
    }
    if (!room_exists($newRoomId)) {
        override_finish($isAjax, $redirectUrl, false, 'The selected hall was not found.', 'err=room');
    }

    // Is the new hall/time taken on that day?
    if ($newStartTime !== null && $newEndTime !== null) {
        $clash = find_room_clash(db(), $newRoomId, $overrideDate, $newStartTime, $newEndTime, $scheduleId);
        if ($clash) {
            override_finish($isAjax, $redirectUrl, false, t('The selected hall is busy at this time: «%s» (%s – %s).', $clash['title'], substr($clash['start_time'], 0, 5), substr($clash['end_time'], 0, 5)), 'err=clash');
        }
    }
} else {
    // A cancellation must not keep old move details
    $newRoomId = $newStartTime = $newEndTime = null;
}

$ok = save_schedule_override(db(), [
    'schedule_id'    => $scheduleId,
    'override_date'  => $overrideDate,
    'action'         => $overrideAction,
    'new_room_id'    => $newRoomId,
    'new_start_time' => $newStartTime,
    'new_end_time'   => $newEndTime,
    'reason'         => $reason
]);

audit('override_save', 'schedule', [
    'schedule_id'    => $scheduleId,
    'title'          => $orig['title'],
    'override_date'  => $overrideDate,
    'action'         => $overrideAction,
    'new_room_id'    => $newRoomId,
    'reason'         => $reason
]);

override_finish($isAjax, $redirectUrl, $ok, $ok ? 'Temporary change saved (' . date('d.m.Y', strtotime($overrideDate)) . ').' : 'The temporary change could not be saved.', 'msg=override_saved');
