<?php
declare(strict_types=1);
/**
 * GitHub webhook: on a push to main, starts the server's update job at once, so the new version shows on the
 * Versions page without waiting for cron. It never applies anything; applying still needs the owner's approval there.
 * Off (plain 404) until _private/config.php has 'deploy_webhook_secret'. Every call must carry GitHub's
 * X-Hub-Signature-256 made with that secret. Setup: docs/UPDATES.md, KEYS.md.
 */
require __DIR__ . '/_private/src/bootstrap.php';

$secret = (string)(cfg()['deploy_webhook_secret'] ?? '');
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || strlen($secret) < 20) { http_response_code(404); exit; }

$body = (string)file_get_contents('php://input', false, null, 0, 1 << 20);
$sig = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
header('Content-Type: text/plain; charset=utf-8');
if (!hash_equals('sha256=' . hash_hmac('sha256', $body, $secret), $sig)) { http_response_code(403); exit("bad signature\n"); }

$event = (string)($_SERVER['HTTP_X_GITHUB_EVENT'] ?? '');
if ($event === 'ping') exit("pong\n");
if ($event !== 'push' || (json_decode($body, true)['ref'] ?? '') !== 'refs/heads/main') exit("ignored\n");

if (versions_kick()) { http_response_code(202); exit("update job started\n"); }
exit("job not started; cron will fetch within 5 minutes\n");
