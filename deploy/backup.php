<?php
declare(strict_types=1);
/**
 * Backup job (CLI only): `php deploy/backup.php nightly` (from the update job every 5 minutes; runs once a day after 03:00)
 * or `php deploy/backup.php now` (the "Back up now" button on surumler.php). See _private/src/backup.php.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/_private/src/bootstrap.php';
require dirname(__DIR__) . '/_private/src/backup.php';
$mode = ($argv[1] ?? '') === 'now' ? 'now' : 'nightly';
if ($mode === 'nightly' && (int)date('G') < 3) exit(0);
$s = backup_run($mode, dirname(__DIR__));
exit(empty($s['ok']) ? 1 : 0);
