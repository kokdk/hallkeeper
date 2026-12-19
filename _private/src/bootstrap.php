<?php
declare(strict_types=1);

// Backward compatibility polyfills (PHP 7.4 - PHP 8.3)
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool {
        return $needle === '' || strpos($haystack, $needle) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool {
        return $needle === '' || substr($haystack, -strlen($needle)) === $needle;
    }
}

// Every page runs on Turkey time (it used to be set only on pages that load ui.php)
date_default_timezone_set('Europe/Istanbul');

require_once __DIR__ . '/i18n.php';
require_once __DIR__ . '/owner.php';

function cfg(): array {
    static $c;
    return $c ??= require __DIR__ . '/../config.php';
}

function e(?string $s): string {
    return i18n_mark(htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
}

function ensure_overrides_table(PDO $db): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS schedule_overrides (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                schedule_id INT UNSIGNED NOT NULL,
                override_date DATE NOT NULL,
                action ENUM('relocate', 'cancel', 'reschedule') NOT NULL DEFAULT 'relocate',
                new_room_id TINYINT UNSIGNED NULL,
                new_start_time TIME NULL,
                new_end_time TIME NULL,
                reason VARCHAR(255) NULL,
                created_by INT UNSIGNED NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_sched_date (schedule_id, override_date),
                KEY idx_date (override_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        ");
    } catch (\Throwable $t) {}
}

function db(): PDO {
    static $p;
    if ($p !== null) return $p;
    $c = cfg()['db'];
    try {
        $p = new PDO(
            'mysql:host=' . $c['host'] . ';dbname=' . $c['name'] . ';charset=utf8mb4',
            $c['user'],
            $c['pass'],
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // MySQL NOW()/CURRENT_TIMESTAMP also runs on Turkey time (UTC+3); the server's time zone may differ
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET sql_mode='STRICT_ALL_TABLES', time_zone='+03:00'",
            ]
        );
        ensure_overrides_table($p);
        return $p;
    } catch (\PDOException $ex) {
        error_log('DB connection error: ' . $ex->getMessage());
        http_response_code(500);
        die("<div style='font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;max-width:600px;margin:50px auto;padding:24px;background:#fce8e6;color:#c5221f;border:1px solid #d93025;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,0.1);'><h3 style='margin-top:0;'>⚠️ Database Connection Error</h3><p style='color:#333;font-size:14px;'>Cannot connect to the database right now. Please try again later.</p></div>");
    }
}

function client_ip(): string {
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/** Username and password of the starter account on an empty install; it must be changed at the first sign-in. */
const STARTER_LOGIN = 'kokdk';

function secure_start(bool $rateLimit = true): void {
    // Errors go to the server error log (error_log), never to the screen
    ini_set('display_errors', '0');
    ini_set('display_startup_errors', '0');
    ini_set('log_errors', '1');
    error_reporting(E_ALL);

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.upload_progress.enabled', '0');
    header_remove('X-Powered-By');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com data:; img-src 'self' data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cache-Control: no-store');
    i18n_start();
    
    // SSL / HTTPS check and automatic redirect
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        || (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);

    $cfgHttps = !empty(cfg()['https']);
    if (!$isHttps && $cfgHttps && php_sapi_name() !== 'cli') {
        $host = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');
        $uri  = $_SERVER['REQUEST_URI'] ?? '/';
        header('Location: https://' . $host . $uri, true, 301);
        exit;
    }

    if ($isHttps) {
        header('Strict-Transport-Security: max-age=31536000');
    }

    session_name('sid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    check_bot_protection($rateLimit);
    i18n_switch($isHttps);

    if (isset($_SESSION['uid'])) {
        refresh_session_user();
        if (!empty($_SESSION['must_change_pw'])
            && !in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), ['profile.php', 'logout.php'], true)) {
            header('Location: profile.php');
            exit;
        }
    }
}

/**
 * Compares the session user with the database on every request:
 * a deleted or deactivated user is signed out, so is a session older than the last password change,
 * and a role or username change applies at once.
 */
function refresh_session_user(): void {
    $u = current_user();
    if (!$u || (int)$u['active'] !== 1 || ($_SESSION['pw'] ??= pw_mark($u['pass_hash'])) !== pw_mark($u['pass_hash'])) {
        $_SESSION = [];
        session_regenerate_id(true);
        return;
    }
    $_SESSION['role']     = $u['role'];
    $_SESSION['username'] = $u['username'];
    $_SESSION['email']    = $u['email'] ?? '';
    $_SESSION['phone']    = $u['phone'] ?? '';
}

function check_bot_protection(bool $rateLimit = true): void {
    $ua = strtolower($_SERVER['HTTP_USER_AGENT'] ?? '');
    
    // Known harmful/scraper bot libraries
    $badAgents = [
        'scrapy', 'python-requests', 'aiohttp', 'libwww-perl', 
        'httpclient', 'wget', 'curl', 'go-http-client', 
        'bytespider', 'gptbot', 'ccbot', 'semrushbot'
    ];
    
    foreach ($badAgents as $bad) {
        if ($ua !== '' && str_contains($ua, $bad)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            exit('Access Denied: Automated bot or scraper access is blocked.');
        }
    }

    // Rate limit per IP / session (at most 30 requests in 5 seconds)
    if ($rateLimit && session_status() === PHP_SESSION_ACTIVE) {
        $now = time();
        if (!isset($_SESSION['rate_req_window']) || ($now - (int)$_SESSION['rate_req_window']) > 5) {
            $_SESSION['rate_req_window'] = $now;
            $_SESSION['rate_req_count'] = 1;
        } else {
            $_SESSION['rate_req_count'] = ((int)$_SESSION['rate_req_count']) + 1;
            if ($_SESSION['rate_req_count'] > 30) {
                http_response_code(429);
                header('Retry-After: 10');
                exit('Too many requests. Please wait a few seconds.');
            }
        }
    }
}

function csrf_token(): string {
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(bool $die = true): bool {
    $token = (string)($_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    $expected = isset($_SESSION['csrf']) ? (string)$_SESSION['csrf'] : '';
    $ok = ($token !== '' && $expected !== '' && hash_equals($expected, $token));

    $o = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($ok && $o !== '') {
        $originHost = parse_url($o, PHP_URL_HOST);
        $serverHost = explode(':', $_SERVER['HTTP_HOST'] ?? '')[0];
        if ($originHost && $serverHost && strtolower($originHost) !== strtolower($serverHost)) {
            $ok = false;
        }
    }

    if (!$ok) {
        if ($die) {
            http_response_code(403);
            exit('Invalid or expired form request (CSRF). Please refresh the page and try again.');
        }
        return false;
    }
    return true;
}

// ── AES-256 encryption (WebDAV password and similar) ──
function encrypt_secret(string $plain): string {
    if ($plain === '') return '';
    $key = hash('sha256', (string)(cfg()['setup_key'] ?? 'salon_secret_salt_2026'), true);
    $iv  = random_bytes(16);
    $cipher = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
    return base64_encode($iv . $cipher);
}

function decrypt_secret(?string $encrypted): string {
    if (empty($encrypted)) return '';
    $raw = base64_decode($encrypted, true);
    if ($raw === false || strlen($raw) <= 16) return '';
    $key    = hash('sha256', (string)(cfg()['setup_key'] ?? 'salon_secret_salt_2026'), true);
    $iv     = substr($raw, 0, 16);
    $cipher = substr($raw, 16);
    return (string)(openssl_decrypt($cipher, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv) ?: '');
}

// ── Database setting functions ──
function get_setting(string $key, ?string $default = null): ?string {
    try {
        $st = db()->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
        $st->execute([$key]);
        $val = $st->fetchColumn();
        return ($val !== false && $val !== null) ? (string)$val : $default;
    } catch (\Throwable $t) {
        return $default;
    }
}

function set_setting(string $key, ?string $value): void {
    try {
        $st = db()->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()");
        $st->execute([$key, $value]);
    } catch (\Throwable $t) {}
}

function audit(string $action, ?string $target = null, array $detail = []): void {
    try {
        $ip = inet_pton(client_ip()) ?: null;
        $ua = mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500);
        $uid = $_SESSION['uid'] ?? null;
        $st = db()->prepare('INSERT INTO audit_log (user_id, action, target, detail, ip, user_agent) VALUES (?, ?, ?, ?, ?, ?)');
        $st->execute([
            $uid,
            $action,
            $target,
            json_encode($detail, JSON_UNESCAPED_UNICODE),
            $ip,
            $ua
        ]);
    } catch (\Throwable $t) {
        // A logging error must not stop the user
    }
}

function login(string $identifier, string $pass): bool {
    $ip = inet_pton(client_ip());
    $eh = hash('sha256', mb_strtolower(trim($identifier)));

    // Checks for more than 5 failed attempts in the last 15 minutes
    $n = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE (ip=? OR email_hash=?) AND created_at > NOW() - INTERVAL 15 MINUTE');
    $n->execute([$ip, $eh]);
    if ((int)$n->fetchColumn() >= 5) {
        audit('login_blocked', null, ['identifier' => $identifier]);
        return false;
    }

    // Look up by username, e-mail or phone
    // The same e-mail/phone may be on several accounts (old records); all are tried, a username match first
    $st = db()->prepare('SELECT id, username, email, phone, pass_hash, role FROM users WHERE (username=? OR (email IS NOT NULL AND email=?) OR (phone IS NOT NULL AND phone=?)) AND active=1 ORDER BY (username=?) DESC, id ASC');
    $st->execute([$identifier, $identifier, $identifier, $identifier]);
    $candidates = $st->fetchAll();

    $ok = false;
    $u = null;
    foreach ($candidates as $c) {
        if (password_verify($pass, $c['pass_hash'])) {
            $ok = true;
            $u = $c;
            break;
        }
    }
    if (!$candidates) {
        // Verify a fake hash to prevent timing attacks
        password_verify($pass, '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ012345');
    }

    if (!$ok) {
        db()->prepare('INSERT INTO login_attempts (ip, email_hash) VALUES (?, ?)')->execute([$ip, $eh]);
        audit('login_fail', null, ['identifier' => $identifier]);
        return false;
    }

    // After a successful sign-in, earlier failed attempts for this username no longer count
    db()->prepare('DELETE FROM login_attempts WHERE email_hash=?')->execute([$eh]);

    login_session($u);
    // Starter account of an empty install (kokdk / kokdk): only the profile opens until a new password is set.
    if (strcasecmp((string)$u['username'], STARTER_LOGIN) === 0 && $pass === STARTER_LOGIN) {
        $_SESSION['must_change_pw'] = 1;
    }
    return true;
}

/** Opens the session (shared by password and passkey sign-in). $u: id, username, email, phone, role */
function login_session(array $u, string $method = 'password'): void {
    session_regenerate_id(true);
    unset($_SESSION['pw']); // set again on the next request
    $_SESSION['uid']      = (int)$u['id'];
    $_SESSION['username'] = $u['username'];
    $_SESSION['email']    = $u['email'] ?? '';
    $_SESSION['phone']    = $u['phone'] ?? '';
    $_SESSION['role']     = $u['role'];

    audit('login_ok', 'users', ['username' => $u['username'], 'role' => $u['role'], 'method' => $method]);
}

function require_login(): void {
    if (!isset($_SESSION['uid'])) {
        header('Location: login.php');
        exit;
    }
}

/** Acts as if the section did not exist for anyone without permission: a plain 404 that never names it. */
function not_found(): never {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    exit('<!DOCTYPE html><html lang="' . lang() . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Page not found</title><style>body{font-family:system-ui,sans-serif;text-align:center;padding:60px 16px;color:#444}a{color:#4f46e5}</style></head><body><h2>Page not found</h2><p><a href="index.php">Back to home page</a></p></body></html>');
}

function require_role(string ...$roles): void {
    require_login();
    if (!in_array($_SESSION['role'] ?? '', $roles, true)) not_found();
}

/** Modules on the hidden permissions screen and the actions that can be set for each. */
const PERM_MODULES = [
    'program'   => ['Programs and calendar',   ['view', 'add', 'edit', 'del']],
    'rooms'     => ['Halls',            ['add', 'edit', 'del']],
    'incidents' => ['Faults',            ['view', 'add', 'edit', 'del']],
    'reports'   => ['Reports',            ['view', 'add', 'edit', 'direct']],
    'weekly'    => ['Weekly reports',   ['view', 'add', 'edit', 'del']],
    'notes'     => ['Classroom notes',     ['view', 'add', 'edit', 'del']],
    'zimmet'    => ['Handovers',              ['view', 'add', 'edit', 'del']],
    'users'     => ['Users',        ['view', 'add', 'edit', 'del']],
    'audit'     => ['Audit log',     ['view']],
    'logs'      => ['System logs',    ['view']],
    'webdav'    => ['WebDAV',              ['view']],
    'passkey'   => ['Passkey sign-in',      ['use']],
    'versions'  => ['Versions',      ['view', 'backup', 'restore', 'apply']],
];
// For a new section add one line here; the Permissions page shows it by itself.
// Modules that can be opened to visitors who are not signed in (view only; downloads and uploads always need a sign-in)
const GUEST_MODULES = ['program' => 'Programs and calendar', 'incidents' => 'Faults', 'weekly' => 'Weekly reports'];
/** Permission that applies when there is no record: the previous version's behaviour. */
function perm_default(string $perm, string $role): bool {
    $admin = ($role === 'admin');
    $noOwner = owner_id() === 0;
    $byRole = [
        'rooms.add' => $noOwner && $admin, 'rooms.edit' => $noOwner && $admin, 'rooms.del' => $noOwner && $admin,
        'incidents.del' => false, 'reports.edit' => $admin, 'reports.direct' => false, 'weekly.add' => $admin, 'weekly.edit' => $admin, 'weekly.del' => $admin,
        'notes.view' => $role === 'editor', 'notes.add' => $role === 'editor', 'notes.edit' => $role === 'editor', 'notes.del' => false,
        'zimmet.view' => $role === 'editor', 'zimmet.add' => $role === 'editor', 'zimmet.edit' => $role === 'editor', 'zimmet.del' => false,
        'users.view' => $admin, 'users.add' => $admin, 'users.edit' => $admin, 'users.del' => $admin,
        'audit.view' => false, 'logs.view' => $admin, 'webdav.view' => $admin,
        'versions.view' => false, 'versions.backup' => false, 'versions.restore' => false, 'versions.apply' => false,
    ];
    return $byRole[$perm] ?? true;
}

/** A user's saved permission exceptions (perm => bool). */
function user_perm_rows(int $uid): array {
    $st = db()->prepare('SELECT perm, allowed FROM user_permissions WHERE user_id = ?');
    $st->execute([$uid]);
    return array_map('boolval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
}

/** May the session user do this action in this module? Called on the server before every action. */
function can(string $module, string $action): bool {
    if (!isset($_SESSION['uid'])) return $action === 'view' && guest_can_view($module);
    if (is_room_owner()) return true;
    if ($action !== 'view' && in_array('view', PERM_MODULES[$module][1] ?? [], true) && !can($module, 'view')) return false;
    static $rows = null;
    $rows ??= user_perm_rows((int)$_SESSION['uid']);
    $perm = "$module.$action";
    return $rows[$perm] ?? perm_default($perm, (string)($_SESSION['role'] ?? ''));
}

/** The same question for another user (a row with id and role), without a session. */
function user_can(array $u, string $module, string $action): bool {
    if ((int)$u['id'] === owner_id()) return true;
    $rows = user_perm_rows((int)$u['id']);
    $ok = fn(string $a): bool => $rows["$module.$a"] ?? perm_default("$module.$a", (string)$u['role']);
    return $ok($action) && ($action === 'view' || !in_array('view', PERM_MODULES[$module][1] ?? [], true) || $ok('view'));
}

/** May a visitor who is not signed in see this module? (the owner ticks it on the Permissions page) */
function guest_can_view(string $module): bool {
    if (!isset(GUEST_MODULES[$module])) return false;
    static $on = null;
    try { $on ??= array_flip(db()->query('SELECT module FROM guest_access')->fetchAll(PDO::FETCH_COLUMN)); }
    catch (\Throwable $t) { $on = []; }   // off if the table is missing (v9 not run)
    return isset($on[$module]);
}

/** Plain 404 without permission to view the page (visitors included). */
function require_view(string $module): void {
    if (!can($module, 'view')) not_found();
}

/** Stops the action without permission. */
function require_can(string $module, string $action): void {
    if (!can($module, $action)) not_found();
}

/** May open the hall management page (any hall permission). */
// ── Deleted items (trash) ──
// kind => [table, label, linked tables [table => column], attachment type]
const TRASH_KINDS = [
    'schedule'  => ['schedule',   'Event', ['schedule_overrides' => 'schedule_id'], 'schedule'],
    'incident'  => ['incidents',  'Fault',    [], 'incident'],
    'room_note' => ['room_notes', 'Note',      [], null],
    'handover'  => ['handovers',  'Handovers',   [], null],
];

/** Moves a record to the trash: writes a copy to trash, then deletes it from its table. */
function trash_delete(string $kind, int $id): bool {
    [$table, , $children, $attType] = TRASH_KINDS[$kind];
    $pdo = db();
    $st = $pdo->prepare("SELECT * FROM `$table` WHERE id=?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return false;
    $data = ['row' => $row, 'children' => []];
    foreach ($children as $ct => $col) {
        $c = $pdo->prepare("SELECT * FROM `$ct` WHERE `$col`=?");
        $c->execute([$id]);
        $data['children'][$ct] = $c->fetchAll(PDO::FETCH_ASSOC);
    }
    if ($attType) {
        $c = $pdo->prepare("SELECT * FROM attachments WHERE entity_type=? AND entity_id=?");
        $c->execute([$attType, $id]);
        $data['children']['attachments'] = $c->fetchAll(PDO::FETCH_ASSOC);
    }
    $title = $kind === 'handover' ? $row['teacher'] . ' – ' . $row['item'] : (string)($row['title'] ?? $row['note'] ?? '');
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO trash (kind, row_id, title, data, deleted_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$kind, $id, mb_substr($title, 0, 255), json_encode($data, JSON_UNESCAPED_UNICODE), $_SESSION['uid'] ?? null]);
        if ($attType) $pdo->prepare('DELETE FROM attachments WHERE entity_type=? AND entity_id=?')->execute([$attType, $id]);
        $pdo->prepare("DELETE FROM `$table` WHERE id=?")->execute([$id]); // linked rows go with CASCADE
        $pdo->commit();
    } catch (\Throwable $t) {
        $pdo->rollBack();
        throw $t;
    }
    return true;
}

/** Writes the row back using only the columns that really exist in the table. */
function trash_insert_row(string $table, array $row): void {
    $cols = db()->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
    $row = array_intersect_key($row, array_flip($cols));
    $names = implode(',', array_map(fn($c) => "`$c`", array_keys($row)));
    db()->prepare("INSERT INTO `$table` ($names) VALUES (" . rtrim(str_repeat('?,', count($row)), ',') . ')')->execute(array_values($row));
}

/** Restores a deleted record; returns a message in Turkish on error, otherwise ''. */
function trash_restore(int $trashId): string {
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM trash WHERE id=?');
    $st->execute([$trashId]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t || !isset(TRASH_KINDS[$t['kind']])) return 'Record not found.';
    $data = json_decode($t['data'], true);
    $pdo->beginTransaction();
    try {
        trash_insert_row(TRASH_KINDS[$t['kind']][0], $data['row']);
        foreach (array_intersect_key($data['children'] ?? [], ['schedule_overrides' => 1, 'attachments' => 1]) as $ct => $rows) {
            foreach ($rows as $r) trash_insert_row($ct, $r);
        }
        $pdo->prepare('DELETE FROM trash WHERE id=?')->execute([$trashId]);
        $pdo->commit();
    } catch (\PDOException $e) {
        $pdo->rollBack();
        return 'Could not restore: its hall or record no longer exists, or the same record already exists.';
    }
    return '';
}

/** Deletes for good; also removes an incident's photo files from disk. */
function trash_purge(int $trashId): void {
    $st = db()->prepare('SELECT data FROM trash WHERE id=?');
    $st->execute([$trashId]);
    $data = json_decode((string)$st->fetchColumn(), true) ?: [];
    foreach ($data['children']['attachments'] ?? [] as $att) {
        $f = dirname(__DIR__) . '/storage/' . $att['file_path'];
        if (is_file($f)) @unlink($f);
    }
    db()->prepare('DELETE FROM trash WHERE id=?')->execute([$trashId]);
}

function can_manage_rooms(): bool {
    return can('rooms', 'add') || can('rooms', 'edit') || can('rooms', 'del');
}

function current_user(): array {
    if (!isset($_SESSION['uid'])) return [];
    static $user;
    if ($user !== null) return $user;
    $st = db()->prepare('SELECT id, username, email, phone, role, active, created_at, pass_hash FROM users WHERE id=?');
    $st->execute([$_SESSION['uid']]);
    $user = $st->fetch() ?: [];
    return $user;
}

/** Ties a session to the password it was opened with: after a password change the other sessions of the account end. */
function pw_mark(string $passHash): string {
    return substr(hash('sha256', $passHash), 0, 16);
}

function change_password(int $uid, string $new_pass): void {
    $hash = password_hash($new_pass, PASSWORD_DEFAULT);
    db()->prepare('UPDATE users SET pass_hash=? WHERE id=?')->execute([$hash, $uid]);
    if ($uid === (int)($_SESSION['uid'] ?? 0)) $_SESSION['pw'] = pw_mark($hash);
    audit('password_changed', 'users', ['target_uid' => $uid]);
}

/**
 * Parses the user agent
 */
function parse_user_agent(?string $ua): array {
    $ua = (string)$ua;
    $res = [
        'device_type' => 'Desktop',
        'os'          => 'Unknown',
        'os_family'   => 'default', // ios, macos, android, windows
        'browser'     => 'Unknown',
        'model'       => '',
        'raw'         => $ua,
    ];

    if ($ua === '') return $res;

    // 1. Device type and model
    if (preg_match('/(tablet|ipad|playbook|silk)|(android(?!.*mobi))/i', $ua)) {
        $res['device_type'] = 'Tablet';
    } elseif (preg_match('/Mobile|iP(hone|od)|Android|BlackBerry|IEMobile|Kindle|Silk-Accelerated|(hpw|web)OS|Opera M(obi|ini)/i', $ua)) {
        $res['device_type'] = 'Phone';
    }

    // Phone/tablet models
    if (preg_match('/iPhone\s*OS\s*([0-9_]+)/i', $ua, $m)) {
        $res['model'] = 'Apple iPhone';
        $res['os'] = 'iOS ' . str_replace('_', '.', $m[1]);
        $res['os_family'] = 'ios';
    } elseif (preg_match('/iPad/i', $ua)) {
        $res['model'] = 'Apple iPad';
        $res['os_family'] = 'ios';
        if (preg_match('/OS\s*([0-9_]+)/i', $ua, $m)) {
            $res['os'] = 'iPadOS ' . str_replace('_', '.', $m[1]);
        }
    } elseif (preg_match('/SM-[A-Z0-9]+|GT-[A-Z0-9]+|Galaxy/i', $ua, $m)) {
        $res['model'] = 'Samsung ' . $m[0];
        $res['os_family'] = 'android';
    } elseif (preg_match('/(Redmi|POCO|Mi\s[A-Z0-9]+|Xiaomi[A-Za-z0-9_-]*)/i', $ua, $m)) {
        $res['model'] = 'Xiaomi (' . $m[0] . ')';
        $res['os_family'] = 'android';
    } elseif (preg_match('/Huawei|HMA-|VOG-|ELE-|TAS-|CLT-/i', $ua, $m)) {
        $res['model'] = 'Huawei (' . $m[0] . ')';
        $res['os_family'] = 'android';
    } elseif (preg_match('/Pixel\s*[0-9a-zA-Z]+/i', $ua, $m)) {
        $res['model'] = 'Google ' . $m[0];
        $res['os_family'] = 'android';
    } elseif (preg_match('/OnePlus[A-Za-z0-9_-]*/i', $ua, $m)) {
        $res['model'] = 'OnePlus';
        $res['os_family'] = 'android';
    }

    // 2. Operating system
    if ($res['os'] === 'Unknown') {
        if (preg_match('/Windows NT 10\.0/i', $ua)) {
            $res['os'] = 'Windows 10 / 11';
            $res['os_family'] = 'windows';
        } elseif (preg_match('/Windows NT 6\.[123]/i', $ua)) {
            $res['os'] = 'Windows 7 / 8';
            $res['os_family'] = 'windows';
        } elseif (preg_match('/Android\s*([0-9\.]+)/i', $ua, $m)) {
            $res['os'] = 'Android ' . $m[1];
            $res['os_family'] = 'android';
        } elseif (preg_match('/Macintosh.*Mac OS X\s*([0-9_]+)/i', $ua, $m)) {
            $res['os'] = 'macOS ' . str_replace('_', '.', $m[1]);
            $res['os_family'] = 'macos';
        } elseif (preg_match('/CrOS/i', $ua)) {
            $res['os'] = 'Chrome OS';
            $res['os_family'] = 'android';
        } elseif (preg_match('/Linux/i', $ua)) {
            $res['os'] = 'Linux';
            $res['os_family'] = 'default';
        }
    }

    // 3. Browser
    if (preg_match('/Edg\/([0-9\.]+)/i', $ua, $m)) {
        $res['browser'] = 'Microsoft Edge ' . explode('.', $m[1])[0];
    } elseif (preg_match('/OPR\/([0-9\.]+)/i', $ua, $m) || preg_match('/Opera\/([0-9\.]+)/i', $ua, $m)) {
        $res['browser'] = 'Opera ' . explode('.', $m[1])[0];
    } elseif (preg_match('/SamsungBrowser\/([0-9\.]+)/i', $ua, $m)) {
        $res['browser'] = 'Samsung Internet ' . explode('.', $m[1])[0];
    } elseif (preg_match('/Chrome\/([0-9\.]+)/i', $ua, $m)) {
        $res['browser'] = 'Google Chrome ' . explode('.', $m[1])[0];
    } elseif (preg_match('/Firefox\/([0-9\.]+)/i', $ua, $m)) {
        $res['browser'] = 'Mozilla Firefox ' . explode('.', $m[1])[0];
    } elseif (preg_match('/Safari\/([0-9\.]+)/i', $ua, $m)) {
        if (preg_match('/Version\/([0-9\.]+)/i', $ua, $v)) {
            $res['browser'] = 'Apple Safari ' . explode('.', $v[1])[0];
        } else {
            $res['browser'] = 'Apple Safari';
        }
    }

    return $res;
}

function detect_os_theme(): string {
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $p = parse_user_agent($ua);
    return $p['os_family'];
}

// Notifications
function unread_notifications(int $uid, ?array $types = null): int {
    try {
        $sql = 'SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0';
        $params = [$uid];
        if ($types) {
            $sql .= ' AND type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
            $params = array_merge($params, $types);
        }
        $st = db()->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    } catch (\Throwable $t) {
        return 0;
    }
}

// Marks only the given types as read (so the reports page does not swallow incident notifications)
function mark_notifications_read(int $uid, ?array $types = null): void {
    try {
        $sql = 'UPDATE notifications SET is_read=1 WHERE user_id=?';
        $params = [$uid];
        if ($types) {
            $sql .= ' AND type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
            $params = array_merge($params, $types);
        }
        db()->prepare($sql)->execute($params);
    } catch (\Throwable $t) {}
}

function add_notification(int $userId, string $type, ?int $refId, string $message): void {
    try {
        $st = db()->prepare('INSERT INTO notifications (user_id, type, reference_id, message) VALUES (?, ?, ?, ?)');
        $st->execute([$userId, $type, $refId, $message]);
    } catch (\Throwable $t) {}
}

function notify_all_admins(string $type, ?int $refId, string $message): void {
    try {
        $admins = db()->query("SELECT id FROM users WHERE role='admin' AND active=1")->fetchAll();
        $st = db()->prepare('INSERT INTO notifications (user_id, type, reference_id, message) VALUES (?, ?, ?, ?)');
        foreach ($admins as $a) {
            $st->execute([(int)$a['id'], $type, $refId, $message]);
        }
    } catch (\Throwable $t) {}
}

function open_incidents_count(?int $roomId = null): int {
    try {
        if ($roomId !== null && $roomId > 0) {
            $st = db()->prepare("SELECT COUNT(*) FROM incidents WHERE room_id=? AND status <> 'resolved'");
            $st->execute([$roomId]);
            return (int)$st->fetchColumn();
        }
        return (int)db()->query("SELECT COUNT(*) FROM incidents WHERE status <> 'resolved'")->fetchColumn();
    } catch (\Throwable $t) {
        return 0;
    }
}

/**
 * Returns all one-day schedule exceptions (moved / cancelled) on a given date
 */
function get_schedule_overrides_for_date(PDO $db, string $date): array {
    try {
        $st = $db->prepare("
            SELECT o.*, nr.name AS new_room_name, u.username AS creator_name 
            FROM schedule_overrides o 
            LEFT JOIN rooms nr ON nr.id = o.new_room_id 
            LEFT JOIN users u ON u.id = o.created_by 
            WHERE o.override_date = ?
        ");
        $st->execute([$date]);
        $rows = $st->fetchAll();
        $map = [];
        foreach ($rows as $r) {
            $map[(int)$r['schedule_id']] = $r;
        }
        return $map;
    } catch (\Throwable $t) {
        return [];
    }
}

/**
 * Adds or updates a one-day change
 */
function save_schedule_override(PDO $db, array $data): bool {
    try {
        $st = $db->prepare("
            INSERT INTO schedule_overrides 
            (schedule_id, override_date, action, new_room_id, new_start_time, new_end_time, reason, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE 
                action = VALUES(action),
                new_room_id = VALUES(new_room_id),
                new_start_time = VALUES(new_start_time),
                new_end_time = VALUES(new_end_time),
                reason = VALUES(reason),
                created_by = VALUES(created_by),
                updated_at = NOW()
        ");
        return $st->execute([
            (int)$data['schedule_id'],
            $data['override_date'],
            $data['action'] ?? 'relocate',
            !empty($data['new_room_id']) ? (int)$data['new_room_id'] : null,
            !empty($data['new_start_time']) ? (string)$data['new_start_time'] : null,
            !empty($data['new_end_time']) ? (string)$data['new_end_time'] : null,
            !empty($data['reason']) ? trim((string)$data['reason']) : null,
            (int)($_SESSION['uid'] ?? 1)
        ]);
    } catch (\Throwable $t) {
        return false;
    }
}

/**
 * Removes the one-day change and returns the schedule to its original state
 */
function delete_schedule_override(PDO $db, int $scheduleId, string $date): bool {
    try {
        $st = $db->prepare("DELETE FROM schedule_overrides WHERE schedule_id = ? AND override_date = ?");
        return $st->execute([$scheduleId, $date]);
    } catch (\Throwable $t) {
        return false;
    }
}

// ── Validation helpers ──
function valid_date(?string $d): bool {
    if ($d === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) return false;
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

// accepts "HH:MM" or "HH:MM:SS"
function valid_time(?string $t): bool {
    return $t !== null && (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $t);
}

function room_exists(int $roomId): bool {
    $st = db()->prepare('SELECT 1 FROM rooms WHERE id=?');
    $st->execute([$roomId]);
    return (bool)$st->fetchColumn();
}

/**
 * Is a value (username / e-mail / phone) used as a sign-in name on another account?
 * Checked across all three, because sign-in accepts any of them.
 */
function login_identifier_taken(?string $value, int $exceptUid = 0): bool {
    if ($value === null || $value === '') return false;
    $st = db()->prepare('SELECT 1 FROM users WHERE (username=? OR email=? OR phone=?) AND id<>? LIMIT 1');
    $st->execute([$value, $value, $value, $exceptUid]);
    return (bool)$st->fetchColumn();
}

// Is this the last active admin? (cannot be demoted, deactivated or deleted)
function is_last_active_admin(int $uid): bool {
    $st = db()->prepare("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1 AND id<>?");
    $st->execute([$uid]);
    $others = (int)$st->fetchColumn();
    $me = db()->prepare("SELECT 1 FROM users WHERE id=? AND role='admin' AND active=1");
    $me->execute([$uid]);
    return $others === 0 && (bool)$me->fetchColumn();
}

/**
 * Applies a one-day exception (cancelled / moved / new time) to a schedule row.
 * relocate and reschedule are handled the same way: only the fields that are filled in change.
 */
function apply_schedule_override(array $r, ?array $ov): array {
    if (!$ov) return $r;
    if ($ov['action'] === 'cancel') {
        $r['is_cancelled_today'] = true;
        $r['override_reason'] = $ov['reason'] ?: t('One-Day Cancellation');
        return $r;
    }
    if (!empty($ov['new_room_id']) && (int)$ov['new_room_id'] !== (int)$r['room_id']) {
        $r['original_room_id']   = (int)$r['room_id'];
        $r['original_room_name'] = $r['room'] ?? '';
        $r['room_id'] = (int)$ov['new_room_id'];
        $r['room']    = $ov['new_room_name'] ?? ($r['room'] ?? '');
    }
    if (!empty($ov['new_start_time'])) $r['start_time'] = $ov['new_start_time'];
    if (!empty($ov['new_end_time']))   $r['end_time']   = $ov['new_end_time'];
    $r['is_relocated_today'] = true;
    $r['override_reason'] = $ov['reason'] ?: t('One-Day Change');
    return $r;
}

/** Version list written by the update job on the server (deploy/updater.php). Empty if there is none. */
function versions_state(): array {
    static $st = null;
    $f = __DIR__ . '/../storage/surumler.json';
    return $st ??= (is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []);
}

/** Number of versions waiting to be applied (newer than the current one). */
function versions_pending(): int {
    $st = versions_state();
    $n = 0;
    foreach ($st['commits'] ?? [] as $c) { if ($c['sha'] === ($st['current'] ?? '')) break; $n++; }
    // The current version is not in the list (nothing applied yet, or the history was rewritten): only the newest one can be applied
    return in_array($st['current'] ?? '', array_column($st['commits'] ?? [], 'sha'), true) ? $n : min($n, 1);
}

/** Progress of the install job on the server (written by deploy/updater.php); [] if there is none. */
function versions_progress(): array {
    $f = __DIR__ . '/../storage/surum_durum.json';
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}

/**
 * If the applied version's deploy/updater.php differs from the copy installed on the server (~/salon-guncelleme/updater.php), installs it.
 * This renews the update job without manual work. It only replaces an existing install, it never creates one.
 * Does nothing while a version is being applied (lock held). Returns true if it installed the file.
 */
function versions_install_updater(): bool {
    $src = dirname(__DIR__, 2) . '/deploy/updater.php';
    $dir = dirname(__DIR__, 3) . '/salon-guncelleme';
    $dst = $dir . '/updater.php';
    if (!@is_file($src) || !@is_file($dst) || @md5_file($src) === @md5_file($dst)) return false;
    $code = (string)file_get_contents($src);
    // Accept only the real updater file, which runs from the command line only
    if (!str_starts_with($code, '<?php') || !str_contains($code, "PHP_SAPI !== 'cli'")) return false;
    $lock = @fopen($dir . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return false;
    $ok = @file_put_contents($dst . '.tmp', $code) !== false && @rename($dst . '.tmp', $dst);
    flock($lock, LOCK_UN);
    fclose($lock);
    return $ok;
}

/**
 * Starts the update job on the server (~/salon-guncelleme/updater.php now) in the background at once: for the webhook and version approval.
 * Returns false if it cannot start (job not installed, exec disabled); cron then does it within 5 minutes.
 */
function versions_kick(): bool {
    return php_job_start(dirname(__DIR__, 3) . '/salon-guncelleme/updater.php', 'now');
}

/** Starts the backup job at once (versions.php "Back up now"). */
function backup_kick(): bool {
    return php_job_start(dirname(__DIR__, 2) . '/deploy/backup.php', 'now');
}

/** Runs a CLI PHP job in the background, detached from the web request. False when exec is off. */
function php_job_start(string $job, string $arg): bool {
    $php = (string)(versions_state()['php'] ?? '') ?: '/opt/cpanel/ea-php82/root/usr/bin/php';
    $off = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    if (!@is_file($job) || !@is_executable($php) || !function_exists('exec') || in_array('exec', $off, true)) return false;
    $detach = @is_executable('/usr/bin/setsid') ? '/usr/bin/setsid ' : ''; // own session, so the web server cannot end it with the request
    @exec($detach . 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($job) . ' ' . escapeshellarg($arg) . ' > /dev/null 2>&1 &', $out, $rc);
    return $rc === 0;
}

/** 'running': the server is applying now, 'pending': an approved request waits, '': idle. A job with no progress for 20 min no longer blocks. */
function versions_busy(): string {
    $p = versions_progress();
    if ($p && empty($p['done']) && time() - (int)strtotime((string)($p['step_at'] ?? '')) < 1200) return 'running';
    return is_file(__DIR__ . '/../storage/surum_istek.json') ? 'pending' : '';
}
