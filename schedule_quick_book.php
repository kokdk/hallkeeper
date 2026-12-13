<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/conflicts.php';

secure_start();
require_can('program', 'add');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

csrf_check();

$roomId      = (int)($_POST['room_id'] ?? 0);
$startDate   = trim((string)($_POST['start_date'] ?? date('Y-m-d')));
$startTime   = trim((string)($_POST['start_time'] ?? ''));
$endTime     = trim((string)($_POST['end_time'] ?? ''));
$title       = trim((string)($_POST['title'] ?? ''));
$instructor  = trim((string)($_POST['instructor'] ?? '')) ?: null;
$note        = trim((string)($_POST['note'] ?? '')) ?: null;
$redirectUrl = trim((string)($_POST['redirect_url'] ?? 'index.php?v=rooms'));

$redirectUrl = str_replace(["\r", "\n"], '', $redirectUrl);
if ($redirectUrl === '' || strpos($redirectUrl, '://') !== false || strpos($redirectUrl, '//') === 0 || strpos($redirectUrl, '\\') !== false) {
    $redirectUrl = 'index.php?v=rooms';
}

$errors = [];
if ($roomId <= 0 || !room_exists($roomId)) {
    $errors[] = 'Lütfen geçerli bir salon seçiniz.';
}
if ($title === '') {
    $errors[] = 'Etkinlik / Tahsis başlığı boş bırakılamaz.';
}
if (!valid_date($startDate)) {
    $errors[] = 'Geçerli bir tarih seçiniz.';
}
if (!valid_time($startTime) || !valid_time($endTime) || strlen($startTime) !== 5 || strlen($endTime) !== 5) {
    $errors[] = 'Başlangıç ve bitiş saatlerini geçerli formatta giriniz.';
} elseif ($startTime >= $endTime) {
    $errors[] = 'Bitiş saati başlangıç saatinden sonra olmalıdır.';
}

$sep = (strpos($redirectUrl, '?') !== false) ? '&' : '?';

if (!empty($errors)) {
    $_SESSION['flash_error'] = implode(' ', array_map('t', $errors));
    header('Location: ' . $redirectUrl . $sep . 'err=quick_book_failed');
    exit;
}

$sTimeFull = $startTime . ':00';
$eTimeFull = $endTime . ':00';

// Çakışma kontrolü (Günübirlik geçici yer değişikliği ve iptaller dahil)
$clash = find_room_clash(db(), $roomId, $startDate, $sTimeFull, $eTimeFull);

if ($clash) {
    $_SESSION['flash_error'] = t('Seçilen saat aralığında (%s – %s) «%s» ile saat çakışması tespit edildi!', $startTime, $endTime, $clash['title']);
    header('Location: ' . $redirectUrl . $sep . 'err=clash');
    exit;
}

// Kaydet
try {
    $st = db()->prepare("
        INSERT INTO schedule 
        (room_id, kind, start_date, end_date, start_time, end_time, title, instructor, status, note, created_by)
        VALUES (?, 'event', ?, ?, ?, ?, ?, ?, 'verified', ?, ?)
    ");
    $st->execute([
        $roomId,
        $startDate,
        $startDate,
        $sTimeFull,
        $eTimeFull,
        $title,
        $instructor,
        $note,
        $_SESSION['uid'] ?? 1
    ]);

    $newId = (int)db()->lastInsertId();
    audit('quick_book_add', 'schedule', [
        'id'         => $newId,
        'title'      => $title,
        'room_id'    => $roomId,
        'start_date' => $startDate,
        'time'       => "$startTime – $endTime"
    ]);

    $_SESSION['flash_success'] = t('«%s» tahsisi başarıyla kaydedildi (%s – %s).', $title, $startTime, $endTime);
    header('Location: ' . $redirectUrl . $sep . 'msg=booked');
    exit;
} catch (\Throwable $e) {
    error_log('quick_book: ' . $e->getMessage());
    $_SESSION['flash_error'] = 'Kayıt sırasında bir hata oluştu. Lütfen bilgileri kontrol edip tekrar deneyin.';
    header('Location: ' . $redirectUrl . $sep . 'err=db');
    exit;
}
