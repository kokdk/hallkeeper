<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';

secure_start();
require_login();
require_view('reports');

$id    = (int)($_GET['id'] ?? 0);
$token = trim((string)($_GET['token'] ?? ''));

if ($id <= 0 || $token === '') {
    http_response_code(400);
    exit('Invalid download link.');
}

$st = db()->prepare("SELECT r.*, rm.name AS room_name FROM reports r LEFT JOIN rooms rm ON rm.id = r.room_id WHERE r.id = ? AND r.file_token = ?");
$st->execute([$id, $token]);
$rep = $st->fetch();

if (!$rep) not_found();

// Security check: only the requester or an admin can download
$uid     = (int)$_SESSION['uid'];
$isAdmin = (($_SESSION['role'] ?? '') === 'admin');
if ((int)$rep['requested_by'] !== $uid && !$isAdmin) not_found();

if ($rep['status'] !== 'ready' || empty($rep['file_name'])) {
    http_response_code(400);
    exit('This report has not been prepared or approved yet.');
}

$filePath = __DIR__ . '/_private/storage/reports/' . basename($rep['file_name']);
if (!file_exists($filePath)) {
    http_response_code(404);
    exit('The report file was not found on the server.');
}

audit('report_download', 'reports', ['report_id' => $id, 'file' => $rep['file_name']]);

$roomClean = !empty($rep['room_name']) ? preg_replace('/[^a-zA-Z0-9_\-]/', '_', $rep['room_name']) : 'all_halls';
// Reports approved before v32 are encrypted zips
$isZip = str_ends_with($rep['file_name'], '.zip');
$downloadName = "Hall_Report_{$roomClean}_{$rep['date_from']}_{$rep['date_to']}." . ($isZip ? 'zip' : 'xlsx');

header('Content-Description: File Transfer');
header('Content-Type: ' . ($isZip ? 'application/zip' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'));
header('Content-Disposition: attachment; filename="' . $downloadName . '"');
header('Expires: 0');
header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
header('Pragma: public');
header('Content-Length: ' . filesize($filePath));

readfile($filePath);
exit;
