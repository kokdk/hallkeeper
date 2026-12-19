<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require_once __DIR__ . '/_private/src/sync_service.php';

// The incidents page loads many small images at once; they must not hit the rate limit and look broken
secure_start(false);
require_login();
session_write_close();

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit('Invalid image ID.');
}

$st = db()->prepare("SELECT * FROM attachments WHERE id=?");
$st->execute([$id]);
$att = $st->fetch();

// A photo is shown to anyone who may see its section (incident → Incidents)
if (!$att || ($att['entity_type'] === 'incident' && !can('incidents', 'view'))) {
    http_response_code(404);
    exit('Image not found.');
}

$mime = in_array($att['mime_type'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) ? $att['mime_type'] : 'application/octet-stream';
$send = function (int $len) use ($mime): void {
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $len);
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
};

while (ob_get_level()) ob_end_clean(); // binary output: no page buffer in between

// Only files in the photo folders (logs/gorseller before v20, yuklemeler/gorseller after); no other path
$path = (string)$att['file_path'];
if (!preg_match('#^(logs|yuklemeler)/gorseller/[A-Za-z0-9_]+/[A-Za-z0-9_-]+\.(jpe?g|png|webp|gif)$#', $path)) {
    http_response_code(404);
    exit('Image not found.');
}

// File kept on the site: photos from before v20 and new ones not yet moved to WebDAV
$localPath = __DIR__ . '/_private/storage/' . $path;
if (is_file($localPath)) {
    $send(filesize($localPath));
    readfile($localPath);
    exit;
}

// A file on WebDAV is passed through the server; the WebDAV address and password never reach the browser
$url = (string)$att['webdav_url'];
if ($url === $path && str_starts_with($url, UPLOAD_PREFIX)) {
    if ((new WebDavClient())->streamFile($url, fn() => $send((int)$att['file_size']))) exit;
}

http_response_code(404);
exit('Photo file not found.');
