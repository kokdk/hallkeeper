<?php
declare(strict_types=1);
// Phone notification endpoint (JSON): key, on, off, test. Only for signed-in users who can approve reports; a plain 404 for others.

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/push.php';

secure_start();
if (!push_allowed() || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') not_found();
csrf_check();
header('Content-Type: application/json; charset=utf-8');
$uid = (int)$_SESSION['uid'];
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$url = (string)($in['endpoint'] ?? '');

try {
    push_table();
    switch ((string)($_GET['do'] ?? '')) {
        case 'key':
            $r = ['key' => push_b64(push_keys()[1])];
            break;
        case 'on':
            if (!push_endpoint_ok($url)) { http_response_code(400); $r = ['error' => 'endpoint']; break; }
            // The same phone under another account: it now belongs to whoever is signed in
            db()->prepare('INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE user_id=VALUES(user_id)')
                ->execute([$uid, $url, hash('sha256', $url)]);
            audit('push_on', 'users', ['uid' => $uid]);
            $r = ['ok' => true];
            break;
        case 'off':
            db()->prepare('DELETE FROM push_subscriptions WHERE endpoint_hash=? AND user_id=?')->execute([hash('sha256', $url), $uid]);
            audit('push_off', 'users', ['uid' => $uid]);
            $r = ['ok' => true];
            break;
        case 'state':
            $st = db()->prepare('SELECT 1 FROM push_subscriptions WHERE endpoint_hash=? AND user_id=?');
            $st->execute([hash('sha256', $url), $uid]);
            $r = ['on' => (bool)$st->fetchColumn()];
            break;
        case 'test':
            $r = ['sent' => push_send([$uid])];
            break;
        default:
            not_found();
    }
} catch (\Throwable $x) {
    error_log('push.php: ' . $x->getMessage());
    http_response_code(500);
    $r = ['error' => 'server'];
}
echo json_encode($r);
