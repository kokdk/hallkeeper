<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/passkey.php';
require __DIR__ . '/_private/src/webdav.php';

secure_start();
// Ziyaretçi dahil yetkisi olmayana sade 404 (giriş sayfasına yönlendirmek sayfanın varlığını belli ederdi)
// Gizli sayfa: yalnız config.php'deki room_manager hesabı görür; diğerlerine yokmuş gibi davran.
if (!is_room_owner()) not_found();

$success = '';
$users = db()->query("SELECT id, username, role, active FROM users ORDER BY active DESC, role, username")->fetchAll();
$owner = mb_strtolower(trim((string)cfg()['room_manager']));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'passkey') {
        $on = !empty($_POST['passkey_on']);
        set_setting('passkey_enabled', $on ? '1' : '0');
        audit('passkey_setting', 'settings', ['enabled' => $on]);
        header('Location: yetkiler.php?ok=pk#passkey');
        exit;
    }
    if (($_POST['action'] ?? '') === 'webdav_backup') {
        $on = !empty($_POST['webdav_backup_on']);
        set_setting('webdav_version_backup', $on ? '1' : '0');
        audit('webdav_version_backup_setting', 'settings', ['enabled' => $on]);
        header('Location: yetkiler.php?ok=dav#surum-yedek');
        exit;
    }
    $pdo = db();
    $pdo->beginTransaction();
    // Giriş yapmamış ziyaretçi: yalnız işaretli bölümleri görür
    $guest = array_values(array_intersect(array_keys(GUEST_MODULES), array_keys((array)($_POST['g'] ?? []))));
    $pdo->exec('DELETE FROM guest_access');
    $gins = $pdo->prepare('INSERT INTO guest_access (module) VALUES (?)');
    foreach ($guest as $m) $gins->execute([$m]);
    $pdo->commit();
    audit('guest_access_update', 'guest_access', ['modules' => $guest]);
    $success = 'Ziyaretçi ayarı kaydedildi.';
}

if (($_GET['ok'] ?? '') === 'pk') $success = 'Passkey ayarı kaydedildi.';
if (($_GET['ok'] ?? '') === 'dav') $success = 'Sürüm yedeği ayarı kaydedildi.';
$guestOn = array_flip(db()->query('SELECT module FROM guest_access')->fetchAll(PDO::FETCH_COLUMN));
page_head('Yetkiler', 'permissions');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Yetkiler</h1>
        <div class="page-subtitle">Bu sayfayı yalnız siz görürsünüz. Bir hesaba dokunun, yetkilerini tek tek işaretleyin.</div>
    </div>
</div>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<h2 class="up-sec-title">Hesaplar</h2>
<div class="ul-list">
    <?php foreach ($users as $u): $isOwner = (mb_strtolower((string)$u['username']) === $owner); ?>
    <a class="ul-row<?= $u['active'] ? '' : ' is-off' ?>" href="kullanici.php?id=<?= (int)$u['id'] ?>#yetkiler">
        <span class="ul-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string)$u['username'], 0, 1))) ?></span>
        <span class="ul-main">
            <span class="ul-name"><?= e($u['username']) ?></span>
            <span class="ul-meta"><?= $isOwner ? 'Siz · tüm yetkiler açık' : ($u['role'] === 'admin' ? 'Yönetici' : 'Editör') ?><?= $u['active'] ? '' : ' · Pasif' ?></span>
        </span>
        <span class="ul-chev" aria-hidden="true">›</span>
    </a>
    <?php endforeach ?>
</div>

<h2 class="up-sec-title">Giriş yapmamış ziyaretçi</h2>
<p class="up-note">Ziyaretçi yalnız işaretli bölümleri görür. Ekleme, düzenleme, silme, indirme ve yükleme ziyaretçiye hiçbir zaman açılmaz.</p>
<form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <div class="up-card">
        <?php foreach (GUEST_MODULES as $m => $label): ?>
        <label class="up-row">
            <span class="up-row-text"><?= e(t($label)) ?> <span class="up-row-sub">Görebilir</span></span>
            <input type="checkbox" class="up-tick" name="g[<?= e($m) ?>]" value="1" <?= isset($guestOn[$m]) ? 'checked' : '' ?>>
        </label>
        <?php endforeach ?>
    </div>
    <div class="up-actions"><button type="submit" class="btn btn-primary">Kaydet</button></div>
</form>

<h2 class="up-sec-title" id="passkey">Passkey girişi</h2>
<p class="up-note">Açıkken Profil'den passkey eklenir ve giriş sayfasında "Passkey ile giriş" görünür. Kapalıyken passkey hiçbir yerde görünmez; şifreyle giriş her zaman açıktır.</p>
<?php if (!pk_https()): ?>
<div class="alert alert-error">Site şu an HTTPS ile açılmadığı için passkey çalışmaz; ayar açık olsa da görünmez.</div>
<?php endif ?>
<form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="passkey">
    <div class="up-card">
        <label class="up-row">
            <span class="up-row-text">Passkey girişi <span class="up-row-sub">Açık</span></span>
            <input type="checkbox" class="up-tick" name="passkey_on" value="1" <?= get_setting('passkey_enabled', '1') === '1' ? 'checked' : '' ?>>
        </label>
    </div>
    <div class="up-actions"><button type="submit" class="btn btn-primary">Kaydet</button></div>
</form>

<?php if ((new WebDavClient())->isEnabled()): // WebDAV kapalıyken ayar hiç görünmez ?>
<h2 class="up-sec-title" id="surum-yedek">Sürüm yedekleri</h2>
<p class="up-note">Açıkken bir sürüm uygulanırken alınan dosya ve veritabanı yedekleri WebDAV'a da kopyalanır. Kopyalanamazsa yükleme yine de sürer; durum Sürümler sayfasında görünür.</p>
<form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="webdav_backup">
    <div class="up-card">
        <label class="up-row">
            <span class="up-row-text">Sürüm yedeklerini WebDAV'a kopyala <span class="up-row-sub">Açık</span></span>
            <input type="checkbox" class="up-tick" name="webdav_backup_on" value="1" <?= get_setting('webdav_version_backup', '1') === '1' ? 'checked' : '' ?>>
        </label>
    </div>
    <div class="up-actions"><button type="submit" class="btn btn-primary">Kaydet</button></div>
</form>
<?php endif ?>

<?php page_foot(); ?>
