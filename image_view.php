<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';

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

if (!$att) {
    http_response_code(404);
    exit('Görsel bulunamadı.');
}

$localPath = __DIR__ . '/_private/storage/' . $att['file_path'];
if (!file_exists($localPath)) {
    http_response_code(404);
    exit('Görsel dosyası sunucuda bulunamadı.');
}

$mime = $att['mime_type'] ?: 'image/jpeg';
header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($localPath));
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');

readfile($localPath);
exit;
