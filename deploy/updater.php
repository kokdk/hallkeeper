<?php
declare(strict_types=1);
/**
 * Server-side updater (CLI only). Runs from cron every 5 minutes, and at once with the argument "now"
 * when the GitHub webhook (webhook.php) or an approval on versions.php starts it.
 * - Fetches the repo with the read-only deploy key. Never applies on its own.
 * - Writes the version list to _private/storage/surumler.json for the owner-only page versions.php.
 * - Applies a version only when that page left an approved request (surum_istek.json):
 *   backup (files + database) first, then extracts the commit into the web root.
 * Installed outside the web root; this copy in deploy/ is the reference (see docs/UPDATES.md, KEYS.md).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

define('HOME', dirname(__DIR__)); // installed at ~/salon-guncelleme/updater.php
const REPO    = HOME . '/salon-repo';
// web.txt: name of the web folder next to this one, only if it is not public_html (for example panel.example.com)
define('WEB', HOME . '/' . (basename(trim((string)@file_get_contents(HOME . '/salon-guncelleme/web.txt'))) ?: 'public_html'));
const BACKUPS = HOME . '/yedek/surumler';
const KEY     = HOME . '/.ssh/salon_deploy';
const STORE   = WEB . '/_private/storage';
const STATE   = STORE . '/surumler.json';
const REQUEST = STORE . '/surum_istek.json';
const PROGRESS = STORE . '/surum_durum.json'; // step-by-step progress shown on versions.php
const LOG     = HOME . '/salon-guncelleme/history.json';
const KEEP    = 20;
// cPanel's MultiPHP block in the web root .htaccess picks the PHP version; losing it drops the site to an old PHP.
const HANDLER = '/# php -- BEGIN cPanel-generated handler.*?# php -- END cPanel-generated handler[^\n]*\n?/s';
$remote = trim((string)@file_get_contents(HOME . '/salon-guncelleme/remote.txt')); // e.g. ssh://git@ssh.github.com:443/OWNER/REPO.git

if (!is_dir(WEB . '/_private')) { fwrite(STDERR, 'No panel in ' . WEB . ". Write the name of its folder in salon-guncelleme/web.txt.\n"); exit(1); }
if (!is_dir(STORE)) mkdir(STORE, 0755, true); // a fresh install does not have it yet
$lock = fopen(HOME . '/salon-guncelleme/.lock', 'c');
if (!$lock) exit(1);
// cron skips a busy run; a "now" run waits for it (up to 15 min), so a push or approval made meanwhile is not missed
for ($tries = in_array('now', $argv ?? [], true) ? 450 : 1; !flock($lock, LOCK_EX | LOCK_NB); sleep(2)) if (--$tries <= 0) exit(0);
putenv('GIT_SSH=' . HOME . '/salon-guncelleme/ssh.sh'); // wrapper uses KEY; old git has no GIT_SSH_COMMAND

/** Runs a command; returns [exit code, output]. Arguments must already be escaped. */
function sh(string $cmd): array { exec($cmd . ' 2>&1', $out, $rc); return [$rc, implode("\n", $out)]; }
function git(string $args): array { return sh('cd ' . escapeshellarg(REPO) . ' && git ' . $args); } // old git has no -C
/** Records the current step for the page; $p['done'] marks the end. */
function progress(array &$p, string $step = ''): void {
    if ($step !== '') $p['step'] = $step;
    $p['step_at'] = date('c');
    save_json(PROGRESS, $p);
}
function save_json(string $file, $data): void {
    $tmp = $file . '.tmp';
    file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    rename($tmp, $file);
}

$error = $remote === '' ? 'remote.txt missing' : '';
if ($error === '' && !is_dir(REPO . '/.git')) {
    [$rc, $o] = sh('git clone --quiet --no-checkout ' . escapeshellarg($remote) . ' ' . escapeshellarg(REPO));
    if ($rc) $error = 'clone: ' . $o;
}
if ($error === '') { [$rc, $o] = git('fetch --quiet --prune origin'); if ($rc) $error = 'fetch: ' . $o; }

$history = is_file(LOG) ? (json_decode((string)file_get_contents(LOG), true) ?: []) : [];
$current = array_values(array_filter($history, fn($h) => !empty($h['ok'])))[0]['sha'] ?? ''; // a failed attempt changed nothing

// ── Approved request from versions.php ──
$req = is_file(REQUEST) ? json_decode((string)file_get_contents(REQUEST), true) : null;
if ($error === '' && is_array($req) && preg_match('/^[0-9a-f]{40}$/', (string)($req['sha'] ?? ''))) {
    $sha = $req['sha'];
    $p = ['sha' => $sha, 'kind' => $req['kind'] ?? 'apply', 'started_at' => date('c'), 'done' => false];
    progress($p, 'check'); // written before the request goes, so the page never sees an idle gap
    @unlink(REQUEST); // one attempt per approval
    $entry = ['sha' => $sha, 'from' => $current, 'kind' => $req['kind'] ?? 'apply', 'by' => (string)($req['by'] ?? ''),
              'requested_at' => $req['at'] ?? '', 'at' => date('c'), 'ok' => false, 'msg' => ''];
    [$rc] = git('merge-base --is-ancestor ' . escapeshellarg($sha) . ' origin/main');
    if ($rc) {
        $entry['msg'] = 'Version is not on the main branch.';
    } else {
        $entry += backup($sha, $p);
        if (empty($entry['backup_ok'])) {
            $entry['msg'] = 'Backup failed, nothing was changed: ' . ($entry['backup_err'] ?? '');
        } else {
            progress($p, 'extract');
            $handler = preg_match(HANDLER, (string)@file_get_contents(WEB . '/.htaccess'), $m) ? $m[0] : '';
            [$rc, $o] = sh('cd ' . escapeshellarg(REPO) . ' && git archive ' . escapeshellarg($sha) . ' | tar -x -C ' . escapeshellarg(WEB));
            if ($rc) {
                $entry['msg'] = 'Extract failed: ' . $o;
            } else {
                htaccess($sha, $handler);
                $entry['ok'] = true;
                progress($p, 'migrate');
                $entry['migrations'] = migrate($current, $sha);
                $entry['msg'] = 'Applied.';
            }
        }
    }
    if (!empty($entry['backup_ok'])) { // the step stays as it was, so a failed apply still shows where it stopped
        $p['webdav'] = 'running';
        progress($p);
        $p['webdav'] = $entry['webdav'] = webdav_copy(array_map(fn($f) => BACKUPS . '/' . trim($f), explode(',', $entry['backup'])));
    }
    array_unshift($history, $entry);
    $history = array_slice($history, 0, 100);
    save_json(LOG, $history);
    if ($entry['ok']) $current = $sha;
    $p['done'] = true;
    $p['ok'] = $entry['ok'];
    progress($p);
    if ($entry['ok']) self_update();
    prune_backups();
}

// ── Version list for the page ──
$commits = [];
if ($error === '') {
    [$rc, $o] = git('log -n ' . KEEP . ' --format=%H%x1f%ct%x1f%s%x1f%b%x1e origin/main');
    foreach (array_filter(explode("\x1e", $o), 'trim') as $rec) {
        [$h, $date, $subject, $body] = array_pad(explode("\x1f", trim($rec)), 4, '');
        [, $files] = git('diff-tree --root --no-commit-id --name-status -r ' . escapeshellarg($h)); // git show on an old git also prints the author and date
        $commits[] = ['sha' => $h, 'date' => date('c', (int)$date), 'subject' => $subject, 'body' => trim($body),
                      'files' => array_slice(array_values(array_filter(explode("\n", $files))), 0, 80)];
    }
}
save_json(STATE, [
    'checked_at' => date('c'), 'error' => $error, 'current' => $current, 'commits' => $commits,
    'history' => array_slice($history, 0, KEEP), 'pending_request' => is_file(REQUEST),
    'php' => PHP_BINARY, // the CLI binary, so the web side can start this job (versions_kick)
]);

// Nightly backup to WebDAV: after 03:00 the backup job decides itself whether today's is still due (see deploy/backup.php).
if ((int)date('G') >= 3 && is_file(WEB . '/deploy/backup.php')) {
    sh('nohup ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(WEB . '/deploy/backup.php') . ' nightly > /dev/null 2>&1 &');
}

/** Files (code only) + database dump before any change. */
function backup(string $sha, array &$p): array {
    @mkdir(BACKUPS, 0700, true);
    progress($p, 'backup_files');
    $stamp = date('Ymd_His') . '_' . substr($sha, 0, 7);
    $files = BACKUPS . "/files_$stamp.tar.gz";
    [$rc, $o] = sh('tar -czf ' . escapeshellarg($files) . ' -C ' . escapeshellarg(WEB)
        . ' --exclude=./_private/storage --exclude=./uploads --exclude=./_private/config.php .');
    if ($rc) return ['backup_ok' => false, 'backup_err' => 'files: ' . $o];
    progress($p, 'backup_db');
    $cfg = require WEB . '/_private/config.php';
    $cnf = tempnam(sys_get_temp_dir(), 'my');
    chmod($cnf, 0600);
    $pass = addcslashes($cfg['db']['pass'], '"\\'); // quotes and backslashes are special in an option file
    file_put_contents($cnf, "[client]\nuser=\"{$cfg['db']['user']}\"\npassword=\"$pass\"\nhost=\"{$cfg['db']['host']}\"\n");
    $db = BACKUPS . "/db_$stamp.sql.gz";
    [$rc, $o] = sh('bash -c ' . escapeshellarg('set -o pipefail; mysqldump --defaults-extra-file=' . escapeshellarg($cnf)
        . ' --single-transaction ' . escapeshellarg($cfg['db']['name']) . ' | gzip > ' . escapeshellarg($db)));
    unlink($cnf);
    if ($rc) return ['backup_ok' => false, 'backup_err' => 'database: ' . $o];
    return ['backup_ok' => true, 'backup' => basename($files) . ', ' . basename($db)];
}

/**
 * The web root .htaccess is left out of the archive (.gitattributes), so the version's copy is written here
 * with the server's PHP handler block kept. Also repairs it after a rollback to a version that still shipped it.
 */
function htaccess(string $sha, string $handler): void {
    $file = WEB . '/.htaccess';
    $cur = (string)@file_get_contents($file);
    [$rc, $repo] = git('show ' . escapeshellarg($sha . ':.htaccess'));
    $body = trim((string)preg_replace(HANDLER, '', $rc ? $cur : $repo));
    $new = $body . "\n" . ($handler === '' ? '' : "\n" . rtrim($handler) . "\n");
    if ($new === $cur) return;
    file_put_contents($file . '.tmp', $new);
    rename($file . '.tmp', $file);
}

/** Forward only: runs sql/migrate_*.sql files added between the old and the new version. */
function migrate(string $from, string $to): array {
    if ($from === '') return [];
    [$rc] = git('merge-base --is-ancestor ' . escapeshellarg($from) . ' ' . escapeshellarg($to));
    if ($rc) return []; // rollback: database is left as it is
    [, $o] = git('diff --name-only --diff-filter=A ' . escapeshellarg($from) . ' ' . escapeshellarg($to) . ' -- sql/');
    $list = array_values(array_filter(explode("\n", $o), fn($f) => preg_match('#^sql/migrate_[\w-]+\.sql$#', $f)));
    natsort($list);
    if (!$list) return [];
    $cfg = require WEB . '/_private/config.php';
    try { // an uncaught error here would lose the history entry of an apply that already happened
        $pdo = new PDO("mysql:host={$cfg['db']['host']};dbname={$cfg['db']['name']};charset=utf8mb4", $cfg['db']['user'], $cfg['db']['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (Throwable $e) { return ['database connection failed: ' . $e->getMessage()]; }
    $done = [];
    foreach ($list as $f) {
        $sql = (string)file_get_contents(WEB . '/' . $f);
        $sql = preg_replace('/^\s*USE\s+`?\w+`?\s*;/mi', '', $sql); // the database comes from config.php
        try { $pdo->exec($sql); $done[] = $f; } catch (Throwable $e) { $done[] = $f . ' (error: ' . $e->getMessage() . ')'; }
    }
    return $done;
}

/**
 * Copies the backups to WebDAV when it is on in the panel and the owner's switch (Permissions page) is on.
 * Runs the panel's own client in a separate process, so its errors can never stop the updater. Returns off, ok or error.
 * shortcut: the client's 30 s request timeout limits file size on slow links; a failure only shows on the Versions page.
 */
function webdav_copy(array $files): string {
    $code = 'require $argv[1]; require $argv[2];'
        . ' $w = new WebDavClient(); if (!$w->isEnabled() || get_setting("webdav_version_backup", "1") !== "1") exit(3);'
        . ' foreach (array_slice($argv, 3) as $f) if (empty($w->uploadAndVerify($f, "yedekler/surum-oncesi/" . basename($f))["success"])) exit(1);';
    [$rc] = sh(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' ' . escapeshellarg(WEB . '/_private/src/bootstrap.php')
        . ' ' . escapeshellarg(WEB . '/_private/src/webdav.php') . ' ' . implode(' ', array_map('escapeshellarg', $files)));
    return $rc === 3 ? 'off' : ($rc === 0 ? 'ok' : 'error');
}

/** Replaces this installed file with the applied version's deploy/updater.php if it changed and passes php -l. */
function self_update(): void {
    $new = WEB . '/deploy/updater.php';
    if (!is_file($new) || md5_file($new) === md5_file(__FILE__)) return;
    [$rc] = sh(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($new));
    if ($rc) return;
    copy($new, __FILE__ . '.tmp');
    rename(__FILE__ . '.tmp', __FILE__);
}

function prune_backups(): void {
    foreach (['files_', 'db_'] as $p) {
        $all = glob(BACKUPS . "/$p*") ?: [];
        rsort($all);
        foreach (array_slice($all, KEEP) as $old) @unlink($old);
    }
}
