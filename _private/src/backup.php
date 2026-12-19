<?php
declare(strict_types=1);
/**
 * Site backup to WebDAV (deploy/backup.php runs it nightly, versions.php can start it at once).
 * Layout under the WebDAV project folder (Permissions → WebDAV "root dir", e.g. "Project Backups/site"):
 *   yedekler/YYYY/MM-Month/DD-MM-YYYY/
 *     full-backup_*.zip                   the site as it is: public_html/ (no config.php) + database/ full dump + README.txt
 *     clean-install_*.zip                 clean install: public_html/ (code, no data) + database/ empty dump + README.txt
 *     shareable-database_*.sql            full data with secrets and personal contact data removed
 *     README.txt                          restore guide
 *   (backups taken before v28 have Turkish file and month names, those before v19 also separate folders; they stay as they are)
 * Nothing is deleted: old backups stay on WebDAV. Status: _private/storage/yedek_durum.json.
 */
require_once __DIR__ . '/sync_service.php';

const BACKUP_MONTHS = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
// Shareable dump: rows of these tables are left out (sign-in credentials and attempt records), structure stays.
const BACKUP_DROP_ROWS = '/^(login_attempts|passkeys|push_subscriptions)$|session|token/i';
// Shareable dump: a column or JSON key whose name has one of these words (split on "_") is blanked.
const BACKUP_SECRET_WORDS = ['pass', 'password', 'passwd', 'pwd', 'secret', 'token', 'hash', 'cred', 'credential', 'otp', 'totp',
    'recovery', 'email', 'mail', 'phone', 'tel', 'gsm', 'ip', 'agent', 'webdav', 'smtp', 'api'];
// Settings rows: also these, since a setting may hold an account name, address or key.
const BACKUP_SETTING_WORDS = ['key', 'user', 'username', 'url', 'host'];
// Shareable dump: in every remaining text value, e-mail addresses, phone numbers and IP addresses are masked.
const BACKUP_TEXT_MASKS = [
    '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i' => '[email]',
    '/(?:\+90|\b0)\s?\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{2}[\s.-]?\d{2}\b/' => '[phone]',
    '/\b(?:\d{1,3}\.){3}\d{1,3}\b/' => '[ip]',
];

function backup_is_secret(string $name, bool $setting = false): bool {
    $words = $setting ? array_merge(BACKUP_SECRET_WORDS, BACKUP_SETTING_WORDS) : BACKUP_SECRET_WORDS;
    return (bool)array_intersect(explode('_', strtolower($name)), $words);
}

function backup_status_file(): string { return __DIR__ . '/../storage/yedek_durum.json'; }
function backup_status(): array {
    return json_decode((string)@file_get_contents(backup_status_file()), true) ?: [];
}
function backup_save_status(array $s): void {
    $f = backup_status_file();
    file_put_contents($f . '.tmp', json_encode($s, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    rename($f . '.tmp', $f);
}

/** Remote folder of a day, relative to the WebDAV project folder. */
function backup_day_dir(int $ts): string {
    $m = (int)date('n', $ts);
    return 'yedekler/' . date('Y', $ts) . '/' . sprintf('%02d-%s', $m, BACKUP_MONTHS[$m]) . '/' . date('d-m-Y', $ts) . '/';
}

/** Value written into the shareable dump for a blanked column. */
function backup_blank(array $col) {
    if ($col['Field'] === 'pass_hash') return '!'; // the panel reads '!' as "no password set"
    if ($col['Null'] === 'YES') return null;
    return preg_match('/int|decimal|float|double/i', $col['Type']) ? 0 : '';
}

/** Blanks sensitive keys inside JSON and masks contact data in text. */
function backup_scrub_value($v) {
    if (is_array($v)) {
        foreach ($v as $k => $x) $v[$k] = is_string($k) && backup_is_secret($k) ? null : backup_scrub_value($x);
        return $v;
    }
    return is_string($v) ? preg_replace(array_keys(BACKUP_TEXT_MASKS), array_values(BACKUP_TEXT_MASKS), $v) : $v;
}

/**
 * Writes a plain SQL dump that phpMyAdmin (or the mysql client) imports as is.
 * $mode: 'full', 'share' (secret rows/columns left out, see the constants above) or 'schema' (tables only, plus one
 * starter account kokdk / kokdk so a fresh install can sign in). Returns [tables, rows].
 */
function backup_dump_db(PDO $db, string $file, string $mode): array {
    $shareable = $mode === 'share';
    $out = fopen($file, 'w');
    $name = (string)$db->query('SELECT DATABASE()')->fetchColumn();
    $notes = ['share' => ' (SHAREABLE: secrets and contact data removed, do not restore over the live site)',
              'schema' => ' (EMPTY: table structure only, for a fresh install; starter sign-in kokdk / kokdk, change it at first sign-in)'];
    fwrite($out, "-- HallKeeper database backup" . ($notes[$mode] ?? '')
        . "\n-- Database: (created on import into the selected database)\n-- Taken: " . date('Y-m-d H:i:s') . " (Europe/Istanbul)\n\n"
        . "SET NAMES utf8mb4;\nSET time_zone = '+03:00';\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");
    $tables = $db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
    $nRows = 0;
    foreach ($tables as [$t]) {
        $q = '`' . str_replace('`', '``', $t) . '`';
        $create = $db->query("SHOW CREATE TABLE $q")->fetch(PDO::FETCH_NUM)[1];
        if ($mode === 'schema') $create = preg_replace('/ AUTO_INCREMENT=\d+/', '', $create);
        fwrite($out, "DROP TABLE IF EXISTS $q;\n$create;\n\n");
        if ($mode === 'schema') {
            if ($t === 'users') fwrite($out, "INSERT INTO $q (username, pass_hash, role, active) VALUES (" . $db->quote(STARTER_LOGIN) . ", "
                . $db->quote(password_hash(STARTER_LOGIN, PASSWORD_DEFAULT)) . ", 'admin', 1);\n\n");
            continue;
        }
        if ($shareable && preg_match(BACKUP_DROP_ROWS, $t)) continue;
        $cols = $db->query("SHOW COLUMNS FROM $q")->fetchAll(PDO::FETCH_ASSOC);
        $isSettings = $t === 'settings';
        $batch = [];
        $st = $db->query("SELECT * FROM $q");
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $vals = [];
            foreach ($cols as $c) {
                $v = $row[$c['Field']];
                if ($shareable && $v !== null) {
                    if (backup_is_secret($c['Field'])
                        || ($isSettings && $c['Field'] === 'setting_value' && backup_is_secret((string)$row['setting_key'], true))) {
                        $v = backup_blank($c);
                    } elseif (is_string($v) && !preg_match('/binary|blob/i', $c['Type'])) {
                        $j = ($v !== '' && ($v[0] === '{' || $v[0] === '[')) ? json_decode($v, true) : null;
                        $v = is_array($j) ? json_encode(backup_scrub_value($j), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : backup_scrub_value($v);
                    }
                }
                $vals[] = $v === null ? 'NULL'
                    : (preg_match('/binary|blob/i', $c['Type']) ? ($v === '' ? "''" : '0x' . bin2hex((string)$v)) : $db->quote((string)$v));
            }
            $batch[] = '(' . implode(',', $vals) . ')';
            $nRows++;
            if (count($batch) >= 100) { fwrite($out, "INSERT INTO $q VALUES\n" . implode(",\n", $batch) . ";\n"); $batch = []; }
        }
        if ($batch) fwrite($out, "INSERT INTO $q VALUES\n" . implode(",\n", $batch) . ";\n");
        fwrite($out, "\n");
    }
    fwrite($out, "SET FOREIGN_KEY_CHECKS = 1;\n");
    fclose($out);
    return [count($tables), $nRows];
}

// Empty site package: these hold the site's own data, so only their .htaccess guard files are kept.
const BACKUP_DATA_PATHS = '#^(_private/storage/|uploads/|\.well-known/|_private/site_owner\.txt$)|(^|/)error_log$|\.(zip|gz)$#';

/**
 * Zips the web root. Always left out: config.php and its copies (passwords), and this job's own temp folder.
 * $empty: also leaves out the site's data (BACKUP_DATA_PATHS), so it is the current code for a fresh install.
 * Site files go under public_html/; $extra (name in zip => local file) is added beside it, so a dump
 * never lands in the web root when the zip is extracted in the hosting home folder.
 */
function backup_zip_site(string $root, string $zipFile, string $tmpDir, bool $empty = false, array $extra = []): int {
    $zip = new ZipArchive();
    if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('could not open the zip');
    $root = rtrim(realpath($root), '/') . '/';
    $tmp = rtrim((string)realpath($tmpDir), '/') . '/';
    $n = 0;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $path = $f->getPathname();
        $rel = substr($path, strlen($root));
        if (!$f->isFile() || $f->isLink() || str_starts_with($path, $tmp)
            || preg_match('#^_private/config\.php#', $rel) || preg_match('#\.tmp$#', $rel)
            || ($empty && preg_match(BACKUP_DATA_PATHS, $rel) && basename($rel) !== '.htaccess')) continue;
        $zip->addFile($path, 'public_html/' . $rel);
        $n++;
    }
    foreach ($extra as $name => $file) $zip->addFile($file, $name);
    if (!$zip->close()) throw new RuntimeException('could not write the zip');
    return $n;
}

function backup_readme(string $stamp, array $names): string {
    $secret = implode(', ', BACKUP_SECRET_WORDS);
    $setting = implode(', ', BACKUP_SETTING_WORDS);
    return <<<TXT
HALLKEEPER BACKUP — $stamp
=========================================

This folder holds two zips and one shareable database:

  {$names['zip']}
      FULL BACKUP: the site as it was that day, with its data. Use this one to bring the site back.
      Inside: public_html/ (every file of the site; for safety WITHOUT _private/config.php),
      database/{$names['full']} (the full database) and this README.txt.
  {$names['empty']}
      CLEAN INSTALL: the site's code as it was that day, with no data at all. For a fresh install.
      Inside: public_html/ (no uploaded photos, reports, logs or config.php),
      database/{$names['schema']} (tables only) and this README.txt.
      It has one starter account: user name kokdk, password kokdk. The site asks for a new password at the first sign-in.
  {$names['share']}
      Shareable database. Passwords and private details are removed.
      Meant for sending to someone else; do not restore it on the live site (nobody could sign in).

Do NOT extract the zips inside public_html, but in the main folder one level above it ("Home" in cPanel):
public_html/ lands in its place, and database/ stays outside, where nobody can open it from the internet.

What is removed from the shareable database
-------------------------------------------
- The rows of the login_attempts, passkeys and push_subscriptions tables (their structure stays).
- Every column whose name has one of these words (split on the underscore): $secret
  Examples: pass_hash, file_password, file_token, email, phone, ip, user_agent, webdav_url.
  The password column becomes "!": no account can sign in with the shared copy.
- In the settings table also these words: $setting
  Examples: webdav_password, webdav_username, webdav_url.
- In all other text, e-mail addresses, phone numbers and IP addresses become [email], [phone], [ip].
- Free text such as notes and descriptions can still hold people's names; look through it before you share it.

GOING BACK ON THE SAME SITE (the site broke and you want its old state)
----------------------------------------------------------------------
1. Download "{$names['zip']}" to your computer and open it there once (for the database file).
2. Database: cPanel → phpMyAdmin → choose the site's database on the left → Import
   → choose database/{$names['full']} → Go (Import).
   The file drops and recreates every table; you do not need to delete any table yourself.
3. Files: cPanel → File Manager → Home (one level above public_html) → Upload → "{$names['zip']}"
   → right-click the file → Extract → target folder Home. Let it overwrite.
   _private/config.php on the server stays in place; do not touch it.
   Then delete the extracted database/ folder and the zip from Home.
4. Open the site and sign in. Done.

INSTALLING ON A NEW SERVER (with the data, or empty)
----------------------------------------------------
Use "{$names['zip']}" to move the site with its data, "{$names['empty']}" to set up an empty site.
For an empty install set room_manager in config.php to kokdk (or create your own account and put its name there).
1. Host: PHP 8.2 (pdo_mysql, zip, curl, openssl), MySQL or MariaDB, HTTPS.
   Choose PHP 8.2 under cPanel → "MultiPHP Manager".
2. cPanel → MySQL Databases: create a database and a user, and give the user all privileges.
3. Extract the zip into Home, as in step 3 above.
4. Copy public_html/_private/config.sample.php to config.php in the same folder and fill it in:
   - db: host (usually localhost), name, user, pass = the details from step 2
   - setup_key: a random value of at least 32 characters
   - room_manager: user name of the owner account
   - deploy_webhook_secret: only if the GitHub webhook is used (optional)
5. Import the .sql file from the zip's database/ folder, as in step 2 above.
6. Sign in. If setup_key differs from the old one, the WebDAV password cannot be decrypted:
   enter it again on the WebDAV settings page (webdav_status.php) and fill in the Project folder.
7. The scheduled job on the server (cron, every 5 minutes) for automatic updates and the nightly backup
   is described in the GitHub repository: docs/RESTORE.md and docs/UPDATES.md.

Backups are never deleted from WebDAV. A new day folder is created every night at 03:00 (Istanbul).

TXT;
}

/**
 * Takes one backup and uploads it. $mode 'nightly' runs at most once a day (3 tries, an hour apart);
 * 'now' always runs. Returns the status written to yedek_durum.json.
 */
function backup_run(string $mode, string $webRoot): array {
    $lock = fopen(__DIR__ . '/../storage/yedek.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return backup_status(); // one already runs
    $s = backup_status();
    $today = date('Y-m-d');
    if ($mode === 'nightly') {
        if (($s['night_day'] ?? '') !== $today) { $s['night_day'] = $today; $s['night_tries'] = 0; $s['night_ok'] = false; }
        if (!empty($s['night_ok']) || $s['night_tries'] >= 3 || time() - (int)strtotime((string)($s['night_at'] ?? '')) < 3600) return $s;
        $s['night_tries']++;
        $s['night_at'] = date('c');
    }
    $s['running_since'] = date('c');
    backup_save_status($s);

    $tmp = __DIR__ . '/../storage/yedek_tmp';
    $ok = false;
    $msg = '';
    $files = [];
    $ts = time();
    $stamp = date('d-m-Y_Hi', $ts);
    $names = ['full' => "full-database_$stamp.sql", 'share' => "shareable-database_$stamp.sql",
              'schema' => "empty-database_$stamp.sql", 'zip' => "full-backup_$stamp.zip",
              'empty' => "clean-install_$stamp.zip", 'readme' => 'README.txt'];
    try {
        $dav = new WebDavClient();
        if (!$dav->isEnabled()) throw new RuntimeException('WebDAV is off or not set up.');
        @mkdir($tmp, 0700, true);
        array_map('unlink', glob("$tmp/*") ?: []);
        [$nT, $nR] = backup_dump_db(db(), "$tmp/{$names['full']}", 'full');
        backup_dump_db(db(), "$tmp/{$names['share']}", 'share');
        backup_dump_db(db(), "$tmp/{$names['schema']}", 'schema');
        file_put_contents("$tmp/{$names['readme']}", backup_readme(date('d.m.Y H:i', $ts), $names));
        $readme = ['README.txt' => "$tmp/{$names['readme']}"];
        $nF = backup_zip_site($webRoot, "$tmp/{$names['zip']}", $tmp, false,
            $readme + ["database/{$names['full']}" => "$tmp/{$names['full']}"]);
        backup_zip_site($webRoot, "$tmp/{$names['empty']}", $tmp, true,
            $readme + ["database/{$names['schema']}" => "$tmp/{$names['schema']}"]);
        $dir = backup_day_dir($ts);
        foreach ([$names['zip'], $names['empty'], $names['share'], $names['readme']] as $file) {
            $r = $dav->uploadAndVerify("$tmp/$file", $dir . $file);
            $files[] = ['name' => $file, 'size' => filesize("$tmp/$file"), 'ok' => !empty($r['success'])];
            if (empty($r['success'])) throw new RuntimeException("$file could not be sent: " . ($r['message'] ?? ''));
        }
        $ok = true;
        $msg = "$nT tables, $nR rows, $nF files.";
    } catch (Throwable $e) {
        $msg = $e->getMessage();
    } finally {
        array_map('unlink', glob("$tmp/*") ?: []); // no local copy: disk space is small, WebDAV keeps them
        @rmdir($tmp);
    }
    $dir = ($dav ?? null) ? trim($dav->projectDir() . '/' . backup_day_dir($ts), '/') : '';
    $s = backup_status();
    $s = array_merge($s, ['at' => date('c'), 'ok' => $ok, 'msg' => $msg, 'mode' => $mode, 'folder' => $dir, 'files' => $files]);
    if ($mode === 'nightly' && $ok) $s['night_ok'] = true;
    unset($s['running_since']);
    backup_save_status($s);
    try {
        append_general_log($ok ? 'BACKUP' : 'BACKUP_ERROR', 'system', $ok ? "Backup taken: $dir" : 'Backup failed', ['message' => $msg]);
    } catch (Throwable $e) {}
    return $s;
}
