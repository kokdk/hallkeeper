<?php
declare(strict_types=1);

// Geriye dönük uyumluluk polyfill'leri (PHP 7.4 - PHP 8.3 uyumlu)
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

// Tüm sayfalar Türkiye saatiyle çalışır (eskiden sadece ui.php yükleyen sayfalarda ayarlıydı)
date_default_timezone_set('Europe/Istanbul');

require_once __DIR__ . '/i18n.php';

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
                // MySQL NOW()/CURRENT_TIMESTAMP da Türkiye saatiyle (UTC+3) çalışsın; sunucu saat dilimi farklı olabilir
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET sql_mode='STRICT_ALL_TABLES', time_zone='+03:00'",
            ]
        );
        ensure_overrides_table($p);
        return $p;
    } catch (\PDOException $ex) {
        error_log('DB baglanti hatasi: ' . $ex->getMessage());
        http_response_code(500);
        die("<div style='font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;max-width:600px;margin:50px auto;padding:24px;background:#fce8e6;color:#c5221f;border:1px solid #d93025;border-radius:12px;box-shadow:0 4px 12px rgba(0,0,0,0.1);'><h3 style='margin-top:0;'>⚠️ Veritabanı Bağlantı Hatası</h3><p style='color:#333;font-size:14px;'>Veritabanına şu anda bağlanılamıyor. Lütfen daha sonra tekrar deneyin.</p></div>");
    }
}

function client_ip(): string {
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/** Boş kurulumdaki başlangıç hesabının kullanıcı adı ve şifresi; ilk girişte değiştirilmesi zorunludur. */
const STARTER_LOGIN = 'kokdk';

function secure_start(bool $rateLimit = true): void {
    // Hatalar ekrana değil sunucu hata günlüğüne (error_log) yazılır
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
    
    // SSL / HTTPS Kontrolü ve Otomatik Yönlendirme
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
 * Oturumdaki kullanıcıyı her istekte veritabanıyla karşılaştırır:
 * silinen veya pasife alınan kullanıcının oturumu kapanır, rol/kullanıcı adı değişikliği hemen geçerli olur.
 */
function refresh_session_user(): void {
    $u = current_user();
    if (!$u || (int)$u['active'] !== 1) {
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
    
    // Bilinen zararlı/kazıyıcı bot kütüphaneleri
    $badAgents = [
        'scrapy', 'python-requests', 'aiohttp', 'libwww-perl', 
        'httpclient', 'wget', 'curl', 'go-http-client', 
        'bytespider', 'gptbot', 'ccbot', 'semrushbot'
    ];
    
    foreach ($badAgents as $bad) {
        if ($ua !== '' && str_contains($ua, $bad)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            exit('Erişim Reddedildi: Otomatik bot veya kazıyıcı (scraper) erişimi engellenmiştir.');
        }
    }

    // IP / Oturum Seviyesinde Hız Sınırı (Rate Limit: 5 saniyede max 30 istek)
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
                exit('Çok fazla istek gönderildi. Lütfen birkaç saniye bekleyin.');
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
            exit('Geçersiz veya süresi dolmuş form isteği (CSRF). Lütfen sayfayı yenileyip tekrar deneyin.');
        }
        return false;
    }
    return true;
}

// ── AES-256 Şifreleme (WebDAV Şifresi vb. için) ──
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

// ── Veritabanı Ayar Fonksiyonları ──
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
        // Log hatası kullanıcı akışını durdurmasın
    }
}

function login(string $identifier, string $pass): bool {
    $ip = inet_pton(client_ip());
    $eh = hash('sha256', mb_strtolower(trim($identifier)));

    // Son 15 dakikada 5'ten fazla başarısız deneme kontrolü
    $n = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE (ip=? OR email_hash=?) AND created_at > NOW() - INTERVAL 15 MINUTE');
    $n->execute([$ip, $eh]);
    if ((int)$n->fetchColumn() >= 5) {
        audit('login_blocked', null, ['identifier' => $identifier]);
        return false;
    }

    // Kullanıcı adı, e-posta veya telefon ile ara
    // Aynı e-posta/telefon birden fazla hesapta olabilir (eski kayıtlar); hepsi denenir, kullanıcı adı eşleşmesi önce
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
        // Zamanlama saldırısını önlemek için sahte hash doğrulaması
        password_verify($pass, '$2y$10$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ012345');
    }

    if (!$ok) {
        db()->prepare('INSERT INTO login_attempts (ip, email_hash) VALUES (?, ?)')->execute([$ip, $eh]);
        audit('login_fail', null, ['identifier' => $identifier]);
        return false;
    }

    // Başarılı girişten sonra bu kullanıcı adının eski hatalı denemeleri sayılmasın
    db()->prepare('DELETE FROM login_attempts WHERE email_hash=?')->execute([$eh]);

    login_session($u);
    // Boş kurulumun başlangıç hesabı (kokdk / kokdk): yeni şifre koyana kadar yalnız profil açılır.
    if (strcasecmp((string)$u['username'], STARTER_LOGIN) === 0 && $pass === STARTER_LOGIN) {
        $_SESSION['must_change_pw'] = 1;
    }
    return true;
}

/** Oturumu açar (şifre ve passkey girişi ortak). $u: id, username, email, phone, role */
function login_session(array $u, string $method = 'password'): void {
    session_regenerate_id(true);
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

/** Yetkisi olmayana bölüm yokmuş gibi davranır: sade 404, bölümün adı geçmez. */
function not_found(): never {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    exit('<!DOCTYPE html><html lang="' . lang() . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Sayfa bulunamadı</title><style>body{font-family:system-ui,sans-serif;text-align:center;padding:60px 16px;color:#444}a{color:#4f46e5}</style></head><body><h2>Sayfa bulunamadı</h2><p><a href="index.php">Ana sayfaya dön</a></p></body></html>');
}

function require_role(string ...$roles): void {
    require_login();
    if (!in_array($_SESSION['role'] ?? '', $roles, true)) not_found();
}

/** Gizli yetki ekranındaki modüller ve her birinde ayarlanabilen işlemler. */
const PERM_MODULES = [
    'program'   => ['Program ve takvim',   ['view', 'add', 'edit', 'del']],
    'rooms'     => ['Salonlar',            ['add', 'edit', 'del']],
    'incidents' => ['Arızalar',            ['view', 'add', 'edit', 'del']],
    'reports'   => ['Raporlar',            ['view', 'add', 'edit']],
    'weekly'    => ['Haftalık raporlar',   ['view', 'add', 'edit', 'del']],
    'notes'     => ['Derslik notları',     ['view', 'add', 'edit', 'del']],
    'zimmet'    => ['Zimmet',              ['view', 'add', 'edit', 'del']],
    'users'     => ['Kullanıcılar',        ['view', 'add', 'edit', 'del']],
    'audit'     => ['Denetim günlüğü',     ['view']],
    'logs'      => ['Sistem kayıtları',    ['view']],
    'webdav'    => ['WebDAV',              ['view']],
    'passkey'   => ['Passkey girişi',      ['use']],
];
// Yeni bir bölüm eklenince buraya bir satır eklenir; Yetkiler sayfası kendiliğinden gösterir.
// Giriş yapmamış ziyaretçiye açılabilecek modüller (yalnız görüntüleme; indirme ve yükleme her zaman giriş ister)
const GUEST_MODULES = ['program' => 'Program ve takvim', 'incidents' => 'Arızalar', 'weekly' => 'Haftalık raporlar'];
const PERM_ACTIONS = ['view' => 'Görebilir', 'add' => 'Ekle', 'edit' => 'Düzenle', 'del' => 'Sil', 'use' => 'Kullanabilir'];

/** config.php'deki 'room_manager' hesabı mı? Gizli Yetkiler sayfası yalnız ona açıktır, yetkileri kapatılamaz. */
function is_room_owner(): bool {
    $owner = trim((string)(cfg()['room_manager'] ?? ''));
    return $owner !== '' && ($_SESSION['role'] ?? '') === 'admin'
        && mb_strtolower($owner) === mb_strtolower((string)($_SESSION['username'] ?? ''));
}

/** Kayıt yoksa geçerli olan yetki: önceki sürümün davranışı. */
function perm_default(string $perm, string $role): bool {
    $admin = ($role === 'admin');
    $noOwner = trim((string)(cfg()['room_manager'] ?? '')) === '';
    $byRole = [
        'rooms.add' => $noOwner && $admin, 'rooms.edit' => $noOwner && $admin, 'rooms.del' => $noOwner && $admin,
        'incidents.del' => false, 'reports.edit' => $admin, 'weekly.add' => $admin, 'weekly.edit' => $admin, 'weekly.del' => $admin,
        'notes.view' => $role === 'editor', 'notes.add' => $role === 'editor', 'notes.edit' => $role === 'editor', 'notes.del' => false,
        'zimmet.view' => $role === 'editor', 'zimmet.add' => $role === 'editor', 'zimmet.edit' => $role === 'editor', 'zimmet.del' => false,
        'users.view' => $admin, 'users.add' => $admin, 'users.edit' => $admin, 'users.del' => $admin,
        'audit.view' => false, 'logs.view' => $admin, 'webdav.view' => $admin,
    ];
    return $byRole[$perm] ?? true;
}

/** Bir kullanıcının kayıtlı yetki istisnaları (perm => bool). */
function user_perm_rows(int $uid): array {
    $st = db()->prepare('SELECT perm, allowed FROM user_permissions WHERE user_id = ?');
    $st->execute([$uid]);
    return array_map('boolval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
}

/** Oturumdaki kullanıcı bu modülde bu işlemi yapabilir mi? Sunucu tarafında her işlemden önce çağrılır. */
function can(string $module, string $action): bool {
    if (!isset($_SESSION['uid'])) return $action === 'view' && guest_can_view($module);
    if (is_room_owner()) return true;
    if ($action !== 'view' && in_array('view', PERM_MODULES[$module][1] ?? [], true) && !can($module, 'view')) return false;
    static $rows = null;
    $rows ??= user_perm_rows((int)$_SESSION['uid']);
    $perm = "$module.$action";
    return $rows[$perm] ?? perm_default($perm, (string)($_SESSION['role'] ?? ''));
}

/** Giriş yapmamış ziyaretçi bu modülü görebilir mi? (Yetkiler sayfasında sahip işaretler) */
function guest_can_view(string $module): bool {
    if (!isset(GUEST_MODULES[$module])) return false;
    static $on = null;
    try { $on ??= array_flip(db()->query('SELECT module FROM guest_access')->fetchAll(PDO::FETCH_COLUMN)); }
    catch (\Throwable $t) { $on = []; }   // tablo yoksa (v9 çalışmadıysa) kapalı
    return isset($on[$module]);
}

/** Sayfayı görme yetkisi yoksa (ziyaretçi dahil) sade 404. */
function require_view(string $module): void {
    if (!can($module, 'view')) not_found();
}

/** Yetki yoksa işlemi durdurur. */
function require_can(string $module, string $action): void {
    if (!can($module, $action)) not_found();
}

/** Salon yönetim sayfasına girebilir mi (herhangi bir salon yetkisi). */
// ── Silinenler (çöp kutusu) ──
// tür => [tablo, etiket, bağlı tablolar [tablo => sütun], ek tipi]
const TRASH_KINDS = [
    'schedule'  => ['schedule',   'Etkinlik', ['schedule_overrides' => 'schedule_id'], 'schedule'],
    'incident'  => ['incidents',  'Arıza',    [], 'incident'],
    'room_note' => ['room_notes', 'Not',      [], null],
    'handover'  => ['handovers',  'Zimmet',   [], null],
];

/** Kaydı silinenlere taşır: kopyasını trash'e yazar, sonra tablodan siler. */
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
        $pdo->prepare("DELETE FROM `$table` WHERE id=?")->execute([$id]); // bağlı satırlar CASCADE ile gider
        $pdo->commit();
    } catch (\Throwable $t) {
        $pdo->rollBack();
        throw $t;
    }
    return true;
}

/** Satırı, yalnız tabloda gerçekten olan sütunlarla geri yazar. */
function trash_insert_row(string $table, array $row): void {
    $cols = db()->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
    $row = array_intersect_key($row, array_flip($cols));
    $names = implode(',', array_map(fn($c) => "`$c`", array_keys($row)));
    db()->prepare("INSERT INTO `$table` ($names) VALUES (" . rtrim(str_repeat('?,', count($row)), ',') . ')')->execute(array_values($row));
}

/** Silinen kaydı geri alır; hata varsa Türkçe mesaj döner, yoksa ''. */
function trash_restore(int $trashId): string {
    $pdo = db();
    $st = $pdo->prepare('SELECT * FROM trash WHERE id=?');
    $st->execute([$trashId]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if (!$t || !isset(TRASH_KINDS[$t['kind']])) return 'Kayıt bulunamadı.';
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
        return 'Geri alınamadı: bağlı olduğu salon ya da kayıt artık yok veya aynı kayıt zaten var.';
    }
    return '';
}

/** Kalıcı siler; arızanın fotoğraf dosyalarını da diskten kaldırır. */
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
    $st = db()->prepare('SELECT id, username, email, phone, role, active, created_at FROM users WHERE id=?');
    $st->execute([$_SESSION['uid']]);
    $user = $st->fetch() ?: [];
    return $user;
}

function change_password(int $uid, string $new_pass): void {
    $hash = password_hash($new_pass, PASSWORD_DEFAULT);
    db()->prepare('UPDATE users SET pass_hash=? WHERE id=?')->execute([$hash, $uid]);
    audit('password_changed', 'users', ['target_uid' => $uid]);
}

/**
 * Kullanıcı Ajanını (User Agent) ayrıştırır
 */
function parse_user_agent(?string $ua): array {
    $ua = (string)$ua;
    $res = [
        'device_type' => 'Masaüstü',
        'os'          => 'Bilinmiyor',
        'os_family'   => 'default', // ios, macos, android, windows
        'browser'     => 'Bilinmiyor',
        'model'       => '',
        'raw'         => $ua,
    ];

    if ($ua === '') return $res;

    // 1. Cihaz Türü ve Model Tespiti
    if (preg_match('/(tablet|ipad|playbook|silk)|(android(?!.*mobi))/i', $ua)) {
        $res['device_type'] = 'Tablet';
    } elseif (preg_match('/Mobile|iP(hone|od)|Android|BlackBerry|IEMobile|Kindle|Silk-Accelerated|(hpw|web)OS|Opera M(obi|ini)/i', $ua)) {
        $res['device_type'] = 'Telefon';
    }

    // Telefon/Tablet Modelleri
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

    // 2. İşletim Sistemi Tespiti
    if ($res['os'] === 'Bilinmiyor') {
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

    // 3. Tarayıcı Tespiti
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

// Bildirim İşlemleri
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

// Yalnızca verilen türleri okundu yapar (rapor sayfası arıza bildirimlerini yutmasın)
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
 * Belirli bir tarihteki tüm geçici program istisnalarını (yer değişikliği / iptal) getirir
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
 * Geçici değişiklik kaydı ekler veya günceller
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
 * Geçici değişikliği kaldırıp programı orijinal haline döndürür
 */
function delete_schedule_override(PDO $db, int $scheduleId, string $date): bool {
    try {
        $st = $db->prepare("DELETE FROM schedule_overrides WHERE schedule_id = ? AND override_date = ?");
        return $st->execute([$scheduleId, $date]);
    } catch (\Throwable $t) {
        return false;
    }
}

// ── Doğrulama yardımcıları ──
function valid_date(?string $d): bool {
    if ($d === null || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m)) return false;
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

// "HH:MM" veya "HH:MM:SS" kabul eder
function valid_time(?string $t): bool {
    return $t !== null && (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $t);
}

function room_exists(int $roomId): bool {
    $st = db()->prepare('SELECT 1 FROM rooms WHERE id=?');
    $st->execute([$roomId]);
    return (bool)$st->fetchColumn();
}

/**
 * Bir değer (kullanıcı adı / e-posta / telefon) başka bir hesapta giriş bilgisi olarak kullanılıyor mu?
 * Girişte üçü de kabul edildiği için çapraz kontrol yapılır.
 */
function login_identifier_taken(?string $value, int $exceptUid = 0): bool {
    if ($value === null || $value === '') return false;
    $st = db()->prepare('SELECT 1 FROM users WHERE (username=? OR email=? OR phone=?) AND id<>? LIMIT 1');
    $st->execute([$value, $value, $value, $exceptUid]);
    return (bool)$st->fetchColumn();
}

// Kalan son aktif yönetici mi? (rolü düşürülemez, pasife alınamaz, silinemez)
function is_last_active_admin(int $uid): bool {
    $st = db()->prepare("SELECT COUNT(*) FROM users WHERE role='admin' AND active=1 AND id<>?");
    $st->execute([$uid]);
    $others = (int)$st->fetchColumn();
    $me = db()->prepare("SELECT 1 FROM users WHERE id=? AND role='admin' AND active=1");
    $me->execute([$uid]);
    return $others === 0 && (bool)$me->fetchColumn();
}

/**
 * Günübirlik istisnayı (iptal / yer / saat değişikliği) bir program satırına uygular.
 * relocate ve reschedule aynı şekilde işlenir: yalnızca dolu gelen alanlar değişir.
 */
function apply_schedule_override(array $r, ?array $ov): array {
    if (!$ov) return $r;
    if ($ov['action'] === 'cancel') {
        $r['is_cancelled_today'] = true;
        $r['override_reason'] = $ov['reason'] ?: t('Günübirlik İptal');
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
    $r['override_reason'] = $ov['reason'] ?: t('Günübirlik Değişiklik');
    return $r;
}

/** Sunucudaki güncelleme görevinin yazdığı sürüm listesi (deploy/updater.php). Yoksa boş. */
function versions_state(): array {
    static $st = null;
    $f = __DIR__ . '/../storage/surumler.json';
    return $st ??= (is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : []);
}

/** Uygulanmayı bekleyen (şu ankinden yeni) sürüm sayısı. */
function versions_pending(): int {
    $st = versions_state();
    $n = 0;
    foreach ($st['commits'] ?? [] as $c) { if ($c['sha'] === ($st['current'] ?? '')) break; $n++; }
    return ($st['current'] ?? '') === '' ? min($n, 1) : $n;
}

/** Sunucudaki yükleme işinin ilerlemesi (deploy/updater.php yazar); yoksa []. */
function versions_progress(): array {
    $f = __DIR__ . '/../storage/surum_durum.json';
    return is_file($f) ? (json_decode((string)file_get_contents($f), true) ?: []) : [];
}

/**
 * Uygulanan sürümdeki deploy/updater.php, sunucudaki kurulu kopyadan (~/salon-guncelleme/updater.php) farklıysa onu kurar.
 * Böylece güncelleme görevi elle değiştirilmeden yenilenir. Yalnız var olan kurulumu değiştirir, yenisini açmaz.
 * Sürüm uygulanırken (kilit tutuluyken) dokunmaz. Kurduysa true.
 */
function versions_install_updater(): bool {
    $src = dirname(__DIR__, 2) . '/deploy/updater.php';
    $dir = dirname(__DIR__, 3) . '/salon-guncelleme';
    $dst = $dir . '/updater.php';
    if (!@is_file($src) || !@is_file($dst) || @md5_file($src) === @md5_file($dst)) return false;
    $code = (string)file_get_contents($src);
    // Yalnız komut satırından çalışan gerçek güncelleme dosyasını kabul et
    if (!str_starts_with($code, '<?php') || !str_contains($code, "PHP_SAPI !== 'cli'")) return false;
    $lock = @fopen($dir . '/.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return false;
    $ok = @file_put_contents($dst . '.tmp', $code) !== false && @rename($dst . '.tmp', $dst);
    flock($lock, LOCK_UN);
    fclose($lock);
    return $ok;
}

/**
 * Sunucudaki güncelleme işini (~/salon-guncelleme/updater.php now) hemen arka planda başlatır: webhook ve sürüm onayı için.
 * Başlatamazsa (iş kurulu değil, exec kapalı) false döner; o zaman cron en geç 5 dakikada yapar.
 */
function versions_kick(): bool {
    return php_job_start(dirname(__DIR__, 3) . '/salon-guncelleme/updater.php', 'now');
}

/** Starts the backup job at once (surumler.php "Back up now"). */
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

/** 'running': sunucu şu an uyguluyor, 'pending': onaylı istek sırada, '': boşta. 20 dk'dır ilerlemeyen iş artık engellemez. */
function versions_busy(): string {
    $p = versions_progress();
    if ($p && empty($p['done']) && time() - (int)strtotime((string)($p['step_at'] ?? '')) < 1200) return 'running';
    return is_file(__DIR__ . '/../storage/surum_istek.json') ? 'pending' : '';
}
