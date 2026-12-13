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

// Güvenli redirect URL doğrulaması (Sadece kendi sitemizin sayfaları, CRLF ve backslash engelleme)
$redirectUrl = str_replace(["\r", "\n"], '', $redirectUrl);
if ($redirectUrl === '' || strpos($redirectUrl, '://') !== false || strpos($redirectUrl, '//') === 0 || strpos($redirectUrl, '\\') !== false) {
    $redirectUrl = 'index.php';
}

// Hata/başarı mesajı: AJAX'ta JSON, normal formda yönlendirme + flash mesajı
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
        echo json_encode(['ok' => false, 'error' => t('Geçersiz program kaydı veya tarih seçimi.')]);
        exit;
    }
    header('Location: ' . $redirectUrl);
    exit;
}

// 1. Geçici Değişikliği Silme / Normale Döndürme
if ($action === 'delete') {
    $ok = delete_schedule_override(db(), $scheduleId, $overrideDate);
    audit('override_delete', 'schedule', [
        'schedule_id'   => $scheduleId,
        'override_date' => $overrideDate
    ]);
    override_finish($isAjax, $redirectUrl, $ok, $ok ? 'Geçici değişiklik kaldırıldı, program normale döndü.' : 'Geçici değişiklik kaldırılamadı.', 'msg=override_deleted');
}

// 2. Geçici Değişiklik Kaydetme (Yer Değiştirme veya İptal)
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
    override_finish($isAjax, $redirectUrl, false, 'Saatleri geçerli biçimde giriniz (SS:DD).', 'err=time_format');
}

// Zaman aralığı mantıksal kontrolü (başlangıç < bitiş olmalı)
if ($overrideAction === 'relocate' && $newStartTime !== null && $newEndTime !== null && $newStartTime >= $newEndTime) {
    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => t('Bitiş saati başlangıç saatinden sonra olmalıdır.')]);
        exit;
    }
    $_SESSION['flash_error'] = 'Bitiş saati başlangıç saatinden sonra olmalıdır.';
    $sep = (strpos($redirectUrl, '?') !== false) ? '&' : '?';
    header('Location: ' . $redirectUrl . $sep . 'err=time_range');
    exit;
}

// Orijinal ders bilgisini al
$schedStmt = db()->prepare("SELECT s.*, r.name AS current_room FROM schedule s JOIN rooms r ON r.id = s.room_id WHERE s.id = ?");
$schedStmt->execute([$scheduleId]);
$orig = $schedStmt->fetch();

if (!$orig) {
    override_finish($isAjax, $redirectUrl, false, 'Kaynak program kaydı bulunamadı.', 'err=not_found');
}

// Ders o tarihte gerçekten var mı? (ör. Salı dersine Perşembe için değişiklik yazılmasın)
$day = new DateTimeImmutable($overrideDate);
if (!entry_dates($orig, $day, $day)) {
    override_finish($isAjax, $redirectUrl, false, t('«%s» %s tarihinde yapılmıyor. Lütfen dersin olduğu bir tarih seçiniz.', $orig['title'], date('d.m.Y', strtotime($overrideDate))), 'err=wrong_date');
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
        override_finish($isAjax, $redirectUrl, false, 'Bitiş saati başlangıç saatinden sonra olmalıdır.', 'err=time_range');
    }
    if (!room_exists($newRoomId)) {
        override_finish($isAjax, $redirectUrl, false, 'Seçilen salon bulunamadı.', 'err=room');
    }

    // Yeni salon/saat o gün dolu mu?
    if ($newStartTime !== null && $newEndTime !== null) {
        $clash = find_room_clash(db(), $newRoomId, $overrideDate, $newStartTime, $newEndTime, $scheduleId);
        if ($clash) {
            override_finish($isAjax, $redirectUrl, false, t('Seçilen salon bu saatte dolu: «%s» (%s – %s).', $clash['title'], substr($clash['start_time'], 0, 5), substr($clash['end_time'], 0, 5)), 'err=clash');
        }
    }
} else {
    // İptalde eski taşıma bilgileri kalmasın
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

override_finish($isAjax, $redirectUrl, $ok, $ok ? 'Geçici değişiklik kaydedildi (' . date('d.m.Y', strtotime($overrideDate)) . ').' : 'Geçici değişiklik kaydedilemedi.', 'msg=override_saved');
