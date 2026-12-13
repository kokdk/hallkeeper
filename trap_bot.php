<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';

// Honeypot Tuzağı: İnsanlar bu gizli bağlantıyı göremez veya tıklayamaz.
// Yalnızca HTML kaynak kodunu tarayan botlar ve yapay zeka kazıyıcılar tıklar.
$ip = client_ip();
$ua = $_SERVER['HTTP_USER_AGENT'] ?? 'Bilinmeyen Bot';

try {
    audit('bot_trapped', 'honeypot', [
        'ip' => $ip,
        'user_agent' => mb_substr((string)$ua, 0, 200),
        'uri' => mb_substr((string)($_SERVER['REQUEST_URI'] ?? ''), 0, 200)
    ]);
} catch (\Throwable $t) {}

http_response_code(403);
header('Content-Type: text/plain; charset=utf-8');
echo t("Erişim Reddedildi: Bot koruma sistemi tarafından şüpheli kazıyıcı (scraper) olarak işaretlendiniz.");
exit;
