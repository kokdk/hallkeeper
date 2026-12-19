<?php
/**
 * HallKeeper installer: one file that sets up the panel on ordinary web hosting.
 *
 * Use: put this file alone in the folder of the (sub)domain and open https://your-domain/install.php
 * It checks the server, downloads the latest main release from GitHub, creates the tables and writes _private/config.php.
 * It never touches an installed panel, another website or a database that has tables, and it deletes itself at the end.
 *
 * Written for PHP 5.4 syntax on purpose: an old server must be able to show the "PHP is too old" message.
 */

define('HK_REPO', 'https://github.com/kokdk/hallkeeper');
define('HK_STATE', __DIR__ . '/install-code.php');   // install code and progress; a PHP file, so visitors cannot read it
define('HK_CONFIG', __DIR__ . '/_private/config.php');

// The copy inside the project (deploy/) and an installed panel answer like a page that does not exist
if (PHP_SAPI === 'cli' || is_file(dirname(__DIR__) . '/_private/src/bootstrap.php') || is_file(HK_CONFIG)) {
    http_response_code(404);
    exit('Not found');
}
if (isset($_GET['ping'])) exit('hallkeeper-ok'); // hk_publish_htaccess() asks for this page

/** A problem the person can fix: what happened, what to do, and technical details for a help request. */
class HkProblem extends Exception
{
    public $fix;
    public $detail;
    public $field;

    public function __construct($what, array $fix, $detail = '', $field = '')
    {
        parent::__construct($what);
        $this->fix = $fix;
        $this->detail = $detail;
        $this->field = $field;
    }
}

function h($s)
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

function hk_post($k)
{
    return isset($_POST[$k]) && is_string($_POST[$k]) ? $_POST[$k] : '';
}

// ── Progress file ──

function hk_state()
{
    $s = is_file(HK_STATE) ? (string)file_get_contents(HK_STATE) : '';
    preg_match('/^Install code: (\S+)$/m', $s, $code);
    preg_match('/^Step: (\w+) ?(.*)$/m', $s, $step);
    return array('code' => $code ? $code[1] : '', 'step' => $step ? $step[1] : 'start', 'db' => $step ? trim($step[2]) : '');
}

/** Steps: start, unpacking, files (unpacked), tables (tables are being created in $db). */
function hk_save($code, $step, $db = '')
{
    $text = "<?php exit; ?>\nHallKeeper installer. This file is deleted when the installation ends.\n\nInstall code: $code\nStep: $step $db\n";
    if (@file_put_contents(HK_STATE, $text, LOCK_EX) !== strlen($text)) {
        throw hk_not_writable(basename(HK_STATE));
    }
}

function hk_not_writable($name)
{
    $e = error_get_last();
    return new HkProblem("The server could not write “{$name}”.", array(
        'Check that the disk space of your hosting account is not full.',
        'In the file manager of your hosting, set the permission of this folder to 755. If that does not help, ask your hosting company to make the folder writable for PHP.',
        'Then press the button again. The installer goes on from where it stopped.',
    ), $e ? $e['message'] : '');
}

// ── 1. Server ──

function hk_is_https()
{
    return (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443);
}

function hk_check_server()
{
    if (PHP_VERSION_ID < 80200) {
        throw new HkProblem('This server runs PHP ' . PHP_VERSION . '. HallKeeper needs PHP 8.2.', array(
            'In cPanel open “MultiPHP Manager” or “Select PHP Version”, choose PHP 8.2 for this domain and save. Other hosting panels have a similar “PHP version” page.',
            'If PHP 8.2 is not in the list, ask your hosting company to add it.',
            'Then open this page again.',
        ));
    }
    $missing = array();
    foreach (array('pdo_mysql', 'zip', 'openssl', 'curl', 'mbstring', 'simplexml') as $x) {
        if (!extension_loaded($x)) $missing[] = $x;
    }
    if ($missing) {
        throw new HkProblem('These PHP extensions are switched off: ' . implode(', ', $missing) . '.', array(
            'In cPanel open “Select PHP Version”, go to the “Extensions” tab and tick them. (pdo_mysql can be listed as nd_pdo_mysql.)',
            'If you do not have that page, send your hosting company this sentence: “Please enable the PHP extensions ' . implode(', ', $missing) . ' for my domain.”',
            'Then open this page again.',
        ));
    }
    if (!hk_is_https()) {
        throw new HkProblem('This page was opened without a secure connection (HTTPS).', array(
            'Open the same address again with https:// at the beginning.',
            'If the browser warns that the connection is not safe, the domain has no certificate yet. In cPanel open “SSL/TLS Status” and press “Run AutoSSL”, or ask your hosting company for a free certificate. It can take up to an hour.',
        ), '', 'https');
    }
    if (!is_writable(__DIR__)) throw hk_not_writable(basename(__DIR__));
}

// ── 2. Files ──

/** GET request. Returns status, body (or the size written to $toFile), final address and the curl error. */
function hk_get($url, $toFile = null, $own = false)
{
    $c = curl_init($url);
    $f = $toFile ? fopen($toFile, 'wb') : null;
    if ($toFile && !$f) throw hk_not_writable(basename($toFile));
    curl_setopt_array($c, array(
        CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => !$own, CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => $own ? 15 : 180, CURLOPT_USERAGENT => 'HallKeeper-Installer',
    ));
    if ($f) curl_setopt($c, CURLOPT_FILE, $f);
    // Only for the request to this same site: the certificate may be brand new, and nothing secret is sent
    if ($own) curl_setopt_array($c, array(CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_PROXY => ''));
    $body = curl_exec($c);
    $r = array('status' => (int)curl_getinfo($c, CURLINFO_HTTP_CODE), 'body' => $body, 'url' => curl_getinfo($c, CURLINFO_EFFECTIVE_URL),
        'errno' => curl_errno($c), 'error' => curl_error($c));
    if ($f) fclose($f);
    return $r;
}

/** The zip to unpack: one uploaded by hand (hallkeeper*.zip), otherwise the latest main release from GitHub. */
function hk_zip()
{
    $own = glob(__DIR__ . '/hallkeeper*.zip');
    if ($own) return $own[0];

    $byHand = array(
        'Press the button again; short connection problems are common.',
        'If it fails again, do this step by hand: open ' . HK_REPO . '/releases/latest, download “Source code (zip)” and upload that zip next to install.php. Do not unpack it and keep its name. Then press the button; the installer uses your file.',
    );
    $r = hk_get(HK_REPO . '/releases/latest');
    if ($r['errno'] || $r['status'] !== 200 || !preg_match('#/releases/tag/([\w.\-]+)$#', $r['url'], $m)) {
        throw new HkProblem('This server could not reach GitHub to download HallKeeper.', $byHand, 'HTTP ' . $r['status'] . ' ' . $r['error']);
    }
    $file = __DIR__ . '/hallkeeper-download.zip';
    $r = hk_get(HK_REPO . '/archive/refs/tags/' . $m[1] . '.zip', $file . '.part');
    if ($r['errno'] || $r['status'] !== 200) {
        @unlink($file . '.part');
        if ($r['errno'] === 23) throw hk_not_writable(basename($file)); // curl: write error
        throw new HkProblem('The download from GitHub stopped before it was complete.', $byHand, 'HTTP ' . $r['status'] . ' ' . $r['error']);
    }
    if (!@rename($file . '.part', $file)) throw hk_not_writable(basename($file));
    return $file;
}

function hk_unpack($code, $step)
{
    $file = hk_zip();
    $zip = new ZipArchive();
    $rc = $zip->open($file, ZipArchive::CHECKCONS);
    $root = $rc === true ? strstr((string)$zip->getNameIndex(0), '/', true) . '/' : '';
    if ($rc !== true || $zip->locateName($root . 'sql/schema.sql') === false || $zip->locateName($root . '_private/config.sample.php') === false) {
        if ($rc === true) $zip->close();
        $name = basename($file);
        if ($name === 'hallkeeper-download.zip') @unlink($file);
        throw new HkProblem("“{$name}” is damaged or is not a HallKeeper release.", array(
            'If you uploaded this zip yourself, delete it, download it again from ' . HK_REPO . '/releases/latest and upload it once more.',
            'Press the button again.',
        ), 'zip ' . var_export($rc, true));
    }

    $files = array();
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $rel = strncmp($name, $root, strlen($root)) === 0 ? substr($name, strlen($root)) : $name;
        if ($rel === '' || substr($rel, -1) === '/') continue;
        if ($rel[0] === '/' || strpos($rel, '\\') !== false || in_array('..', explode('/', $rel), true)) {
            throw new HkProblem('The zip contains an unsafe file name, so nothing was unpacked.', array('Delete the zip and download it only from ' . HK_REPO . '/releases/latest.'), $name);
        }
        $files[$i] = $rel;
    }

    // First time: never write over another website. After an interrupted run the files are ours and are written again.
    if ($step === 'start') {
        $top = array('index.html' => 1, 'index.htm' => 1);
        foreach ($files as $rel) $top[strtok($rel, '/')] = 1;
        unset($top['.htaccess'], $top['install.php']);
        $taken = array();
        foreach (array_keys($top) as $n) if (file_exists(__DIR__ . '/' . $n)) $taken[] = $n;
        if ($taken) {
            $zip->close();
            throw new HkProblem('This folder already has files of a website, so nothing was changed. Found: ' . implode(', ', array_slice($taken, 0, 8)) . '.', array(
                'If these files belong to a website you use, do not delete them. Make a subdomain (for example panel.your-domain.com) in your hosting panel, upload install.php to its folder and open it there.',
                'If it is only the welcome page of the hosting company (often index.html), delete or rename it in the file manager and press the button again.',
            ));
        }
    }

    hk_save($code, 'unpacking');
    @set_time_limit(300);
    foreach ($files as $i => $rel) {
        if ($rel === '.htaccess') { $htaccess = $zip->getFromIndex($i); continue; }
        $path = __DIR__ . '/' . $rel;
        $data = $zip->getFromIndex($i);
        if (!is_dir(dirname($path)) && !@mkdir(dirname($path), 0755, true) && !is_dir(dirname($path))) throw hk_not_writable(dirname($rel));
        if ($data === false || @file_put_contents($path, $data) !== strlen($data)) throw hk_not_writable($rel);
        @chmod($path, 0644);
    }
    $sha = $zip->getArchiveComment(); // GitHub writes the commit into the zip
    $zip->close();
    if (!isset($htaccess) && preg_match('/^[0-9a-f]{40}$/', (string)$sha)) {
        // The root .htaccess is not part of the release zip (.gitattributes); the private folders bring their own
        $r = hk_get(str_replace('github.com', 'raw.githubusercontent.com', HK_REPO) . '/' . $sha . '/.htaccess');
        if ($r['status'] === 200) $htaccess = $r['body'];
    }
    hk_publish_htaccess(isset($htaccess) ? $htaccess : '');
    hk_save($code, 'files');
}

/**
 * Puts .htaccess in place last, and takes it back if the server cannot run with it (every page would show error 500).
 * Then makes sure that visitors cannot read _private/. An empty $new leaves the server's own file alone.
 */
function hk_publish_htaccess($new)
{
    $path = __DIR__ . '/.htaccess';
    $old = is_file($path) ? (string)file_get_contents($path) : null;
    $handler = '';
    if ($old !== null && preg_match('/^# php -- BEGIN cPanel-generated handler.*?^# php -- END cPanel-generated handler[^\n]*$/ms', $old, $m)) {
        $handler = "\n" . $m[0] . "\n"; // the PHP version chosen in cPanel lives in this block
    }
    if ($new !== '' && $old !== null && trim(str_replace(trim($handler), '', $old)) !== '' && strpos($old, '# Page names used before v28') === false) {
        @file_put_contents($path . '.before-hallkeeper', $old);
    }
    $test = __DIR__ . '/_private/install-check.txt';
    $token = bin2hex(random_bytes(16));
    if (($new !== '' && @file_put_contents($path, $new . $handler) === false) || @file_put_contents($test, $token) === false) throw hk_not_writable('.htaccess');

    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
    $base = 'https://' . $host . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
    $page = hk_get($base . '/' . rawurlencode(basename(__FILE__)) . '?ping=1', null, true);
    $private = hk_get($base . '/_private/install-check.txt', null, true);
    @unlink($test);

    // Some servers cannot open their own address; then there is no answer to judge and the installation goes on
    if ($new !== '' && $page['status'] >= 500) {
        if ($old === null) @unlink($path); else @file_put_contents($path, $old);
        throw new HkProblem('This server does not accept the settings file .htaccess, so it was taken back.', array(
            'Send your hosting company this sentence: “My site shows error 500 because of my .htaccess file. Please allow Options, FilesMatch, mod_rewrite and AddType in .htaccess (AllowOverride All).”',
            'When they have answered, press the button again.',
        ), 'HTTP ' . $page['status']);
    }
    if ($private['status'] === 200 && strpos((string)$private['body'], $token) !== false) {
        throw new HkProblem('This server ignores .htaccess, so visitors could read the private folder. The installation was stopped to protect your data.', array(
            'Send your hosting company this sentence: “Please turn on .htaccess support (Apache AllowOverride All) for my domain.”',
            'If the server is your own and runs nginx, block the addresses that start with /_private/ and /sql/ in the nginx settings.',
            'Then press the button again.',
        ), '_private is public');
    }
}

// ── 3. Database ──

function hk_connect($host, $user, $pass, $name = null)
{
    return new PDO('mysql:host=' . $host . ($name === null ? '' : ';dbname=' . $name) . ';charset=utf8mb4', $user, $pass, array(
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10,
    ));
}

/** Turns a database error into words. The password is never part of these messages. */
function hk_db_problem(PDOException $e, $host, $user, $name, array $visible = array())
{
    $no = (int)(isset($e->errorInfo[1]) ? $e->errorInfo[1] : $e->getCode());
    $detail = 'MySQL ' . $no . ': ' . $e->getMessage();
    $where = 'In cPanel these are on the page “MySQL Databases”.';
    if ($no === 1045 || $no === 1698) {
        return new HkProblem('The database user name or password is wrong.', array(
            'Check the user name. On most hosting it starts with your account name, for example account_user. ' . $where,
            'Type the password again. Capital letters matter, and a copied password can have a space at the end.',
            'If you do not remember the password, set a new one for this database user in your hosting panel and type it here.',
        ), $detail, 'user');
    }
    if ($no === 1044 || $no === 1049) {
        $fix = array();
        if ($visible) $fix[] = 'The user name and password are right. This user can open: ' . implode(', ', $visible) . '. If yours is in this list, type it exactly like that.';
        $fix[] = 'Check the database name. On most hosting it starts with your account name, for example account_hall. ' . $where;
        $fix[] = 'If the name is right, the user is not connected to the database: on the same page use “Add User To Database”, choose both and tick “ALL PRIVILEGES”.';
        $fix[] = 'If you have not made a database yet, create an empty one there first.';
        return new HkProblem("The user “{$user}” cannot open a database named “{$name}”.", $fix, $detail, 'name');
    }
    if (in_array($no, array(2002, 2003, 2005, 1130), true)) {
        return new HkProblem("The database server “{$host}” did not answer.", array(
            'On most hosting the server is localhost. Type localhost and try again.',
            'If your hosting company gave you another server address, copy it exactly, without http:// and without a port number.',
            'If the address is right, the database server may be down for a moment. Wait a few minutes and try again.',
        ), $detail, 'host');
    }
    if (in_array($no, array(1040, 1203, 1226), true)) {
        return new HkProblem('The database server is too busy right now.', array('Wait a few minutes and press the button again.', 'If it goes on, tell your hosting company.'), $detail);
    }
    if (in_array($no, array(1142, 1227, 1370), true)) {
        return new HkProblem("The user “{$user}” is not allowed to create tables in “{$name}”.", array(
            'In cPanel open “MySQL Databases”, find “Add User To Database”, choose this user and this database and tick “ALL PRIVILEGES”.', 'Then press the button again.',
        ), $detail, 'user');
    }
    return new HkProblem('The database answered with an error.', array(
        'Press the button again.',
        'If it stays the same, send the technical details below to your hosting company, or open a question at ' . HK_REPO . '/issues.',
    ), $detail);
}

/** Statements of sql/schema.sql. The file has one statement per “;” at the end of a line. */
function hk_schema()
{
    $sql = (string)@file_get_contents(__DIR__ . '/sql/schema.sql');
    $sql = preg_replace('/^(--.*|\/\*M!999999.*)$/m', '', $sql);
    $list = array_values(array_filter(array_map('trim', preg_split('/;\s*$/m', $sql)), 'strlen'));
    preg_match_all('/^CREATE TABLE `(\w+)`/m', $sql, $m);
    if (count($m[1]) < 10) {
        throw new HkProblem('The file sql/schema.sql is missing or damaged.', array('Delete install-code.php in the file manager and the files next to it except install.php, then open this page again to start over.'));
    }
    return array($list, $m[1]);
}

function hk_drop(PDO $db, array $tables)
{
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($tables as $t) $db->exec('DROP TABLE IF EXISTS `' . $t . '`');
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
}

function hk_install_database($state, $host, $name, $user, $pass)
{
    foreach (array('host' => array($host, 'database server'), 'name' => array($name, 'database name'), 'user' => array($user, 'database user name')) as $field => $v) {
        if ($v[0] === '') throw new HkProblem('The ' . $v[1] . ' is empty.', array('Fill in this box and press the button again.'), '', $field);
        if (preg_match('/[;\s\'"`\/\\\\]/', $v[0]) || ($field === 'host' && strpos($v[0], ':') !== false)) {
            throw new HkProblem('The ' . $v[1] . ' has a character that cannot be part of it.', array(
                $field === 'host' ? 'Write only the server name, for example localhost, without http:// and without a port number.' : 'Copy it again from your hosting panel, without spaces or quotation marks.',
            ), '', $field);
        }
    }

    try {
        $server = hk_connect($host, $user, $pass);
    } catch (PDOException $e) {
        throw hk_db_problem($e, $host, $user, $name);
    }
    try {
        $db = hk_connect($host, $user, $pass, $name);
    } catch (PDOException $e) {
        $visible = array();
        try {
            $visible = array_values(array_diff($server->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN), array('information_schema', 'performance_schema', 'mysql', 'sys')));
        } catch (PDOException $x) {
            // only a hint
        }
        throw hk_db_problem($e, $host, $user, $name, $visible);
    }

    list($statements, $tables) = hk_schema();
    $config = hk_prepare_config($host, $name, $user, $pass); // before the tables: if it cannot be written, the database stays untouched

    try {
        $db->exec("SET sql_mode='STRICT_ALL_TABLES'");
        $there = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if ($there && $state['step'] === 'tables' && $state['db'] === $name && !array_diff($there, $tables)) {
            hk_drop($db, $tables); // left over from our own interrupted run
            $there = array();
        }
        if ($there) {
            @unlink($config);
            throw new HkProblem("The database “{$name}” is not empty (" . count($there) . ' tables), so nothing was changed.', array(
                'Create a new, empty database in your hosting panel and type its name here. This is the safest way.',
                'If you are moving an existing HallKeeper, do not use this installer; follow ' . HK_REPO . '/blob/main/docs/RESTORE.md.',
                'Empty this database only if you are sure that nothing uses it.',
            ), 'First table: ' . $there[0], 'name');
        }
        hk_save($state['code'], 'tables', $name);
        foreach ($statements as $s) $db->exec($s);
        $made = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff($tables, $made) || (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 1) throw new PDOException('tables are incomplete');
    } catch (PDOException $e) {
        @unlink($config);
        try {
            if (hk_state_is_tables($name)) hk_drop($db, $tables);
            hk_save($state['code'], 'files');
        } catch (Exception $x) {
            // the next run cleans up, because the step is still “tables”
        }
        throw hk_db_problem($e, $host, $user, $name);
    }

    if (!@rename($config, HK_CONFIG)) throw hk_not_writable('_private/config.php');
}

function hk_state_is_tables($name)
{
    $s = hk_state();
    return $s['step'] === 'tables' && $s['db'] === $name;
}

/** Fills in config.sample.php and returns the path of the finished file, not yet in use. */
function hk_prepare_config($host, $name, $user, $pass)
{
    $text = strtr((string)@file_get_contents(__DIR__ . '/_private/config.sample.php'), array(
        "'host' => 'localhost'" => "'host' => " . var_export($host, true),
        "'DATABASE_NAME'" => var_export($name, true),
        "'DATABASE_USER'" => var_export($user, true),
        "'DATABASE_PASSWORD'" => var_export($pass, true),
        "'A_RANDOM_VALUE_OF_AT_LEAST_32_CHARACTERS'" => "'" . bin2hex(random_bytes(32)) . "'",
        "'room_manager' => ''" => "'room_manager' => 'kokdk'",
    ));
    $file = __DIR__ . '/_private/config-' . bin2hex(random_bytes(8)) . '.php';
    if (@file_put_contents($file, $text) !== strlen($text)) throw hk_not_writable('_private/config.php');
    @chmod($file, 0600);
    $c = include $file;
    if (!is_array($c) || $c['db'] !== array('host' => $host, 'name' => $name, 'user' => $user, 'pass' => $pass) || strlen($c['setup_key']) !== 64 || $c['room_manager'] !== 'kokdk') {
        @unlink($file);
        throw new HkProblem('The settings file could not be prepared.', array('Open a question at ' . HK_REPO . '/issues and add the technical details below.'), 'config.sample.php has an unknown form');
    }
    return $file;
}

// ── Run ──

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

// A fatal error or a time-out must not leave an empty page
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        hk_page('server', new HkProblem('The server stopped the installer in the middle of its work.', array(
            'Open this page again and press the same button. The installer goes on from where it stopped.',
            'If it stops at the same place again, ask your hosting company to raise the PHP time limit (max_execution_time) to 300 seconds and the memory limit (memory_limit) to 128 MB.',
        ), $e['message']));
    }
});

$problem = null;
$view = 'server';
$state = array('code' => '', 'step' => 'start', 'db' => '');
$form = array('host' => 'localhost', 'name' => '', 'user' => '');
$done = false;
try {
    hk_check_server();
    $view = 'code';
    $state = hk_state();
    if ($state['code'] === '') {
        $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ'; // no characters that look or sound alike
        $code = '';
        for ($i = 0; $i < 10; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        hk_save($code, 'start');
        $state = hk_state();
    }

    session_name('hkinstall');
    session_set_cookie_params(array('path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Strict'));
    session_start();
    $action = $_SERVER['REQUEST_METHOD'] === 'POST' ? hk_post('action') : '';
    if ($action === 'code') {
        if (!hash_equals($state['code'], strtoupper(preg_replace('/\s+/', '', hk_post('code'))))) {
            sleep(1);
            throw new HkProblem('This is not the install code.', array(
                'In the file manager of your hosting, open the file install-code.php next to install.php (choose View or Edit). The code is on the line that starts with “Install code”.',
                'If you do not see the file, refresh the file manager.',
            ), '', 'code');
        }
        session_regenerate_id(true);
        $_SESSION['hk_code'] = $state['code'];
        $_SESSION['hk_csrf'] = bin2hex(random_bytes(16));
        $action = '';
    }

    if (isset($_SESSION['hk_code']) && hash_equals($state['code'], $_SESSION['hk_code'])) {
        $ready = $state['step'] === 'files' || $state['step'] === 'tables';
        $view = $ready ? 'database' : 'files';
        if ($action !== '' && !hash_equals($_SESSION['hk_csrf'], hk_post('csrf'))) {
            throw new HkProblem('The page was open for too long.', array('Press the button once more.'));
        }
        if ($action === 'files' && !$ready) {
            hk_unpack($state['code'], $state['step']);
            $view = 'database';
        } elseif ($action === 'database' && $ready) {
            foreach (array('host', 'name', 'user') as $k) $form[$k] = trim(hk_post($k));
            hk_install_database($state, $form['host'], $form['name'], $form['user'], hk_post('pass'));
            $view = 'done';
            $done = true;
        }
    } elseif ($action !== '' ) {
        throw new HkProblem('Your session ended.', array('Type the install code again. Nothing is lost; the installer goes on from where it stopped.'));
    }
} catch (HkProblem $e) {
    $problem = $e;
} catch (Exception $e) {
    $problem = new HkProblem('Something unexpected happened.', array('Press the button again.', 'If it stays the same, open a question at ' . HK_REPO . '/issues and add the technical details below.'), get_class($e) . ': ' . $e->getMessage());
}

$left = array();
if ($done) {
    $_SESSION = array();
    session_destroy();
    foreach (array_merge(array(HK_STATE, __FILE__), glob(__DIR__ . '/hallkeeper*.zip')) as $f) if (!@unlink($f)) $left[] = basename($f);
}
hk_page($view, $problem, $form, $left);

// ── Page ──

function hk_page($view, $problem = null, $form = array(), $left = array())
{
    $steps = array('server' => 1, 'code' => 1, 'files' => 2, 'database' => 3, 'done' => 4);
    $titles = array('server' => 'Server check', 'code' => 'Install code', 'files' => 'Get the files', 'database' => 'Connect the database', 'done' => 'HallKeeper is ready');
    $csrf = isset($_SESSION['hk_csrf']) ? $_SESSION['hk_csrf'] : '';
    $bad = $problem ? $problem->field : '';
    $mark = function ($f) use ($bad) { return $f === $bad ? ' aria-invalid="true" aria-describedby="problem"' : ''; };
    $v = function ($k) use ($form) { return h(isset($form[$k]) ? $form[$k] : ''); };
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $problem ? 'Problem: ' : '' ?><?= h($titles[$view]) ?> — HallKeeper installer</title>
<style>
:root { color-scheme: light dark; --bg:#f4f5fa; --card:#fff; --text:#171923; --soft:#4a5063; --line:#c9cede; --main:#4338ca; --on:#fff; --bad:#b3261e; --badbg:#fdeceb; --ok:#146c43; }
@media (prefers-color-scheme: dark) { :root { --bg:#0f1118; --card:#1a1d28; --text:#f1f2f7; --soft:#b9bfd0; --line:#4a5166; --main:#a5b4fc; --on:#11131c; --bad:#ffb4ab; --badbg:#3a1614; --ok:#7ddba9; } }
* { box-sizing: border-box; }
body { margin:0; padding:24px 16px; background:var(--bg); color:var(--text); font:17px/1.55 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
main { max-width:640px; margin:0 auto; background:var(--card); border:1px solid var(--line); border-radius:14px; padding:24px; overflow-wrap:anywhere; }
h1 { font-size:26px; line-height:1.25; margin:4px 0 12px; }
h2 { font-size:20px; margin:0 0 8px; }
.step { color:var(--soft); margin:0; font-size:15px; }
.problem { border:2px solid var(--bad); background:var(--badbg); border-radius:10px; padding:16px; margin:16px 0; }
.problem h2 { color:var(--bad); }
.problem:focus, h1:focus { outline:none; }
li { margin:6px 0; }
label { display:block; font-weight:600; margin:16px 0 4px; }
input { width:100%; font:inherit; color:inherit; background:var(--bg); border:1px solid var(--line); border-radius:8px; padding:11px 12px; }
input[aria-invalid] { border:2px solid var(--bad); }
input:focus-visible, button:focus-visible, a:focus-visible, summary:focus-visible { outline:3px solid var(--main); outline-offset:2px; }
.hint { color:var(--soft); font-size:15px; margin:4px 0 0; }
button, .button { display:inline-block; margin-top:20px; font:inherit; font-weight:600; border:0; border-radius:9px; padding:12px 20px; background:var(--main); color:var(--on); text-decoration:none; cursor:pointer; }
a { color:var(--main); }
code { font-size:.95em; }
</style>
</head>
<body>
<main>
<p class="step">HallKeeper installer · step <?= $steps[$view] ?> of 4</p>
<h1 tabindex="-1"><?= h($titles[$view]) ?></h1>
<?php if ($problem): ?>
<section class="problem" id="problem" role="alert" tabindex="-1">
<h2><?= h($problem->getMessage()) ?></h2>
<p><strong>How to fix it</strong></p>
<ol><?php foreach ($problem->fix as $f): ?><li><?= h($f) ?></li><?php endforeach ?></ol>
<?php if (trim($problem->detail) !== ''): ?><details><summary>Technical details</summary><p><code><?= h($problem->detail) ?></code></p></details><?php endif ?>
</section>
<?php endif ?>

<?php if ($view === 'server'): ?>
<p><a class="button" href="<?= h(($problem && $problem->field === 'https' ? 'https://' . (isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '') . $_SERVER['SCRIPT_NAME'] : $_SERVER['SCRIPT_NAME'])) ?>">Check again</a></p>

<?php elseif ($view === 'code'): ?>
<p>The server is ready. To show that this site is yours, open the file <code>install-code.php</code> in the file manager of your hosting. It is next to <code>install.php</code>. Type the code you see there.</p>
<form method="post">
<input type="hidden" name="action" value="code">
<label for="code">Install code (10 letters and numbers)</label>
<input id="code" name="code" required autocomplete="off" autocapitalize="characters" spellcheck="false"<?= $mark('code') ?>>
<button type="submit">Continue</button>
</form>

<?php elseif ($view === 'files'): ?>
<p>The installer now downloads the latest HallKeeper release from GitHub and unpacks it in this folder. It can take a minute; do not close the page.</p>
<form method="post">
<input type="hidden" name="action" value="files"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<button type="submit"><?= $problem ? 'Try again' : 'Download and unpack' ?></button>
</form>

<?php elseif ($view === 'database'): ?>
<p>The files are in place. In your hosting panel create an <strong>empty database</strong> and a database user, and give the user all privileges on it (in cPanel: “MySQL Databases”). Then fill in the same details here.</p>
<form method="post">
<input type="hidden" name="action" value="database"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
<label for="host">Database server</label>
<input id="host" name="host" value="<?= $v('host') ?>" required autocapitalize="none" spellcheck="false"<?= $mark('host') ?>>
<p class="hint">Almost always localhost.</p>
<label for="name">Database name</label>
<input id="name" name="name" value="<?= $v('name') ?>" required autocapitalize="none" spellcheck="false" autocomplete="off"<?= $mark('name') ?>>
<label for="user">Database user name</label>
<input id="user" name="user" value="<?= $v('user') ?>" required autocapitalize="none" spellcheck="false" autocomplete="off"<?= $mark('user') ?>>
<label for="pass">Database password</label>
<input id="pass" name="pass" type="password" autocomplete="off">
<p class="hint">For safety the password box is always empty after an error; type it again.</p>
<button type="submit"><?= $problem ? 'Try again' : 'Install' ?></button>
</form>

<?php else: ?>
<p>The tables and the settings file were created<?= $left ? '.' : ', and the installer deleted itself.' ?></p>
<?php if ($left): ?><p><strong>Delete these files yourself in the file manager:</strong> <?= h(implode(', ', $left)) ?></p><?php endif ?>
<p><strong>Sign in now and choose your own password.</strong> Every new installation starts with the same account, so until you change it other people could sign in too.</p>
<p>User name: <code>kokdk</code><br>Password: <code>kokdk</code></p>
<p><a class="button" href="login.php">Go to the sign-in page</a></p>
<?php endif ?>
</main>
<script>(document.getElementById('problem') || document.querySelector('h1')).focus();</script>
</body>
</html>
<?php
}
