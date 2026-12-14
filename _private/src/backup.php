<?php
declare(strict_types=1);
/**
 * Site backup to WebDAV (deploy/backup.php runs it nightly, surumler.php can start it at once).
 * Layout under the WebDAV project folder (Permissions → WebDAV "root dir", e.g. "Proje Yedekleri/site"):
 *   yedekler/YYYY/MM-Ay/DD-MM-YYYY/
 *     tam-yedek_*.zip                     the site as it is: public_html/ (no config.php) + veritabani/ full dump + BENI-OKU.txt
 *     bos-kurulum_*.zip                   clean install: public_html/ (code, no data) + veritabani/ empty dump + BENI-OKU.txt
 *     paylasilabilir-veritabani_*.sql     full data with secrets and personal contact data removed
 *     BENI-OKU.txt                        restore guide (Turkish)
 *   (backups taken before v19 have veritabani/ and site-dosyalari/ folders instead; they stay as they are)
 * Nothing is deleted: old backups stay on WebDAV. Status: _private/storage/yedek_durum.json.
 */
require_once __DIR__ . '/sync_service.php';

const BACKUP_MONTHS = ['', 'Ocak', 'Subat', 'Mart', 'Nisan', 'Mayis', 'Haziran', 'Temmuz', 'Agustos', 'Eylul', 'Ekim', 'Kasim', 'Aralik'];
// Shareable dump: rows of these tables are left out (sign-in credentials and attempt records), structure stays.
const BACKUP_DROP_ROWS = '/^(login_attempts|passkeys)$|session|token/i';
// Shareable dump: a column or JSON key whose name has one of these words (split on "_") is blanked.
const BACKUP_SECRET_WORDS = ['pass', 'password', 'passwd', 'pwd', 'secret', 'token', 'hash', 'cred', 'credential', 'otp', 'totp',
    'recovery', 'email', 'mail', 'phone', 'tel', 'gsm', 'ip', 'agent', 'webdav', 'smtp', 'api'];
// Settings rows: also these, since a setting may hold an account name, address or key.
const BACKUP_SETTING_WORDS = ['key', 'user', 'username', 'url', 'host'];
// Shareable dump: in every remaining text value, e-mail addresses, phone numbers and IP addresses are masked.
const BACKUP_TEXT_MASKS = [
    '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i' => '[e-posta]',
    '/(?:\+90|\b0)\s?\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{2}[\s.-]?\d{2}\b/' => '[telefon]',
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
    fwrite($out, "-- Salon panel database backup" . ($notes[$mode] ?? '')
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
    if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('zip açılamadı');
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
    if (!$zip->close()) throw new RuntimeException('zip yazılamadı');
    return $n;
}

function backup_readme(string $stamp, array $names): string {
    $secret = implode(', ', BACKUP_SECRET_WORDS);
    $setting = implode(', ', BACKUP_SETTING_WORDS);
    return <<<TXT
SALON PANELİ YEDEĞİ — $stamp
=========================================

Bu klasörde iki zip ve bir paylaşılabilir veritabanı var:

  {$names['zip']}
      TAM YEDEK: sitenin o günkü hali, verileriyle birlikte. Siteyi geri döndürmek için bunu kullanın.
      İçinde: public_html/ (sitenin bütün dosyaları; güvenlik için _private/config.php YOKTUR),
      veritabani/{$names['full']} (tam veritabanı) ve bu BENI-OKU.txt.
  {$names['empty']}
      BOŞ KURULUM: sitenin o günkü kodu, içinde hiç veri yok. Sıfırdan kurulum içindir.
      İçinde: public_html/ (yüklenen resimler, raporlar, kayıtlar ve config.php yok),
      veritabani/{$names['schema']} (yalnız tablolar) ve bu BENI-OKU.txt.
      Tek bir başlangıç hesabı vardır: kullanıcı adı kokdk, şifre kokdk. İlk girişte site şifreyi değiştirmenizi ister.
  {$names['share']}
      Paylaşılabilir veritabanı. Şifreler ve gizli bilgiler çıkarılmıştır.
      Başkasına göndermek içindir; canlı siteye geri yüklemeyin (kimse giriş yapamaz).

Zipleri public_html'in İÇİNE değil, bir üstündeki ana klasöre (cPanel'de "Home") çıkartın:
public_html/ klasörü yerine oturur, veritabani/ klasörü dışarıda kalır ve internetten açılamaz.

Paylaşılabilir veritabanında çıkarılanlar
-----------------------------------------
- login_attempts ve passkeys tablolarının satırları (yapıları durur).
- Adında (alt çizgiyle ayrılmış) şu kelimelerden biri geçen her sütun: $secret
  Örnek: pass_hash, file_password, file_token, email, phone, ip, user_agent, webdav_url.
  Şifre sütunu "!" olur: paylaşılan kopyada hiçbir hesapla giriş yapılamaz.
- Ayarlar (settings) tablosunda ayrıca şu kelimeler: $setting
  Örnek: webdav_password, webdav_username, webdav_url.
- Kalan bütün metinlerde e-posta adresi, telefon numarası ve IP adresi [e-posta], [telefon], [ip] olarak değiştirilir.
- Not, açıklama gibi serbest metinlerde ad soyad gibi bilgiler kalabilir; paylaşmadan önce göz atın.

AYNI SİTEYE GERİ DÖNMEK (site bozuldu, eski hâline dönmek istiyorsunuz)
----------------------------------------------------------------------
1. "{$names['zip']}" dosyasını bilgisayarınıza indirin ve bilgisayarda bir kez açın (veritabanı dosyası için).
2. Veritabanı: cPanel → phpMyAdmin → soldan sitenin veritabanını seçin → İçe Aktar (Import)
   → veritabani/{$names['full']} dosyasını seçin → Git (Import).
   Dosya her tabloyu önce silip yeniden kurar; ayrıca tablo silmeniz gerekmez.
3. Dosyalar: cPanel → Dosya Yöneticisi → Home (public_html'in bir üstü) → Yükle (Upload) → "{$names['zip']}"
   → dosyaya sağ tıklayın → Çıkart (Extract) → hedef Home klasörü. Üzerine yazılsın.
   Sunucudaki _private/config.php yerinde kalır; ona dokunmayın.
   Sonra Home içinde çıkan veritabani/ klasörünü ve zip dosyasını silin.
4. Siteyi açıp giriş yapın. Bitti.

YENİ BİR SUNUCUYA KURMAK (verileriyle ya da boş)
-------------------------------------------------
Verileriyle taşımak için "{$names['zip']}", boş bir site kurmak için "{$names['empty']}" kullanın.
Boş kurulumda config.php içindeki room_manager değerini kokdk yapın (ya da kendi hesabınızı açıp onu yazın).
1. Host: PHP 8.2 (pdo_mysql, zip, curl, openssl), MySQL veya MariaDB, HTTPS.
   cPanel → "MultiPHP Manager" ile PHP 8.2 seçin.
2. cPanel → MySQL Databases: yeni veritabanı ve kullanıcı açın, kullanıcıya tüm yetkileri verin.
3. Zip'i yukarıdaki 3. adımdaki gibi Home klasörüne çıkartın.
4. public_html/_private/config.sample.php dosyasını aynı klasöre config.php adıyla kopyalayıp doldurun:
   - db: host (genelde localhost), name, user, pass = 2. adımdaki bilgiler
   - setup_key: en az 32 karakter rastgele bir değer
   - room_manager: sahip hesabın kullanıcı adı
   - deploy_webhook_secret: GitHub webhook kullanılacaksa (isteğe bağlı)
5. Zip'teki veritabani/ klasöründeki .sql dosyasını yukarıdaki 2. adımdaki gibi içe aktarın.
6. Giriş yapın. setup_key eskisinden farklıysa WebDAV şifresi çözülemez:
   WebDAV ayarları sayfasında (webdav_status.php) şifreyi yeniden girin ve Proje klasörünü yazın.
7. Otomatik güncelleme ve gece yedeği için sunucudaki zamanlanmış görev (cron, 5 dakikada bir)
   ayrıntıları GitHub deposunda: docs/RESTORE.md ve docs/UPDATES.md.

Yedekler WebDAV'da hiç silinmez. Her gece 03:00'te (İstanbul) yeni bir gün klasörü açılır.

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
    $names = ['full' => "tam-veritabani_$stamp.sql", 'share' => "paylasilabilir-veritabani_$stamp.sql",
              'schema' => "bos-veritabani-yapi_$stamp.sql", 'zip' => "tam-yedek_$stamp.zip",
              'empty' => "bos-kurulum_$stamp.zip", 'readme' => 'BENI-OKU.txt'];
    try {
        $dav = new WebDavClient();
        if (!$dav->isEnabled()) throw new RuntimeException('WebDAV kapalı ya da ayarlı değil.');
        @mkdir($tmp, 0700, true);
        array_map('unlink', glob("$tmp/*") ?: []);
        [$nT, $nR] = backup_dump_db(db(), "$tmp/{$names['full']}", 'full');
        backup_dump_db(db(), "$tmp/{$names['share']}", 'share');
        backup_dump_db(db(), "$tmp/{$names['schema']}", 'schema');
        file_put_contents("$tmp/{$names['readme']}", backup_readme(date('d.m.Y H:i', $ts), $names));
        $readme = ['BENI-OKU.txt' => "$tmp/{$names['readme']}"];
        $nF = backup_zip_site($webRoot, "$tmp/{$names['zip']}", $tmp, false,
            $readme + ["veritabani/{$names['full']}" => "$tmp/{$names['full']}"]);
        backup_zip_site($webRoot, "$tmp/{$names['empty']}", $tmp, true,
            $readme + ["veritabani/{$names['schema']}" => "$tmp/{$names['schema']}"]);
        $dir = backup_day_dir($ts);
        foreach ([$names['zip'], $names['empty'], $names['share'], $names['readme']] as $file) {
            $r = $dav->uploadAndVerify("$tmp/$file", $dir . $file);
            $files[] = ['name' => $file, 'size' => filesize("$tmp/$file"), 'ok' => !empty($r['success'])];
            if (empty($r['success'])) throw new RuntimeException("$file gönderilemedi: " . ($r['message'] ?? ''));
        }
        $ok = true;
        $msg = "$nT tablo, $nR satır, $nF dosya.";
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
        append_general_log($ok ? 'YEDEK' : 'YEDEK_HATA', 'sistem', $ok ? "Yedek alındı: $dir" : 'Yedek alınamadı', ['mesaj' => $msg]);
    } catch (Throwable $e) {}
    return $s;
}
