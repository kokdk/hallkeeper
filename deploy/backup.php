<?php
declare(strict_types=1);
/**
 * Backup job (CLI only): `php deploy/backup.php nightly` (from the update job every 5 minutes; runs once a day after 03:00)
 * or `php deploy/backup.php now` (the "Back up now" button on surumler.php). See _private/src/backup.php.
 * Each run first moves photos still waiting on the site to WebDAV (see move_pending_uploads).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/_private/src/bootstrap.php';
require dirname(__DIR__) . '/_private/src/backup.php';
$mode = ($argv[1] ?? '') === 'now' ? 'now' : 'nightly';
// shortcut: the update job starts this only after 03:00, so a waiting photo moves on the next upload or after 03:00; add a cron line if that is too slow
try { move_pending_uploads(); } catch (Throwable $e) {}
if ($mode === 'nightly' && (int)date('G') < 3) exit(0);
$s = backup_run($mode, dirname(__DIR__));
exit(empty($s['ok']) ? 1 : 0);
