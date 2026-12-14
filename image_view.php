<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require_once __DIR__ . '/_private/src/sync_service.php';

// Arıza sayfasında çok sayıda küçük resim aynı anda yüklenir; hız sınırına takılıp kırık görünmesinler
secure_start(false);
require_login();
session_write_close();

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit('Geçersiz görsel ID.');
}

$st = db()->prepare("SELECT * FROM attachments WHERE id=?");
$st->execute([$id]);
$att = $st->fetch();

// Görsel, ait olduğu bölümü görme yetkisi olana gösterilir (arıza → Arızalar)
if (!$att || ($att['entity_type'] === 'incident' && !can('incidents', 'view'))) {
    http_response_code(404);
    exit('Görsel bulunamadı.');
}

$mime = in_array($att['mime_type'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) ? $att['mime_type'] : 'application/octet-stream';
$send = function (int $len) use ($mime): void {
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $len);
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
};

while (ob_get_level()) ob_end_clean(); // binary output: no page buffer in between

// Yalnız görsel klasörlerindeki dosyalar (v20 öncesi logs/gorseller, sonrası yuklemeler/gorseller); başka yol yok
$path = (string)$att['file_path'];
if (!preg_match('#^(logs|yuklemeler)/gorseller/[A-Za-z0-9_]+/[A-Za-z0-9_-]+\.(jpe?g|png|webp|gif)$#', $path)) {
    http_response_code(404);
    exit('Görsel bulunamadı.');
}

// Sitede duran dosya: v20 öncesi görseller ve WebDAV'a henüz taşınamamış yenileri
$localPath = __DIR__ . '/_private/storage/' . $path;
if (is_file($localPath)) {
    $send(filesize($localPath));
    readfile($localPath);
    exit;
}

// WebDAV'daki dosya sunucu üzerinden aktarılır; WebDAV adresi ve şifresi tarayıcıya gitmez
$url = (string)$att['webdav_url'];
if ($url === $path && str_starts_with($url, UPLOAD_PREFIX)) {
    if ((new WebDavClient())->streamFile($url, fn() => $send((int)$att['file_size']))) exit;
}

http_response_code(404);
exit('Görsel dosyası bulunamadı.');
