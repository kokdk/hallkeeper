<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/passkey.php';
require __DIR__ . '/_private/src/webdav.php';

secure_start();
// Plain 404 for anyone without permission, visitors included (a redirect to the sign-in page would reveal that the page exists)
// Hidden page: only the room_manager account from config.php sees it; for others, act as if it did not exist.
if (!is_room_owner()) not_found();

$success = '';
$users = db()->query("SELECT id, username, role, active FROM users ORDER BY active DESC, role, username")->fetchAll();
$owner = mb_strtolower(trim((string)cfg()['room_manager']));
$davOn = (new WebDavClient())->isEnabled();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'site_settings') {
        $on = !empty($_POST['passkey_on']);
        set_setting('passkey_enabled', $on ? '1' : '0');
        audit('passkey_setting', 'settings', ['enabled' => $on]);
        if ($davOn) { // The row is hidden while WebDAV is off; a setting that was not sent must not change
            $on = !empty($_POST['webdav_backup_on']);
            set_setting('webdav_version_backup', $on ? '1' : '0');
            audit('webdav_version_backup_setting', 'settings', ['enabled' => $on]);
        }
        header('Location: permissions.php?ok=set#settings');
        exit;
    }
    $pdo = db();
    $pdo->beginTransaction();
    // Visitors who are not signed in see only the ticked sections
    $guest = array_values(array_intersect(array_keys(GUEST_MODULES), array_keys((array)($_POST['g'] ?? []))));
    $pdo->exec('DELETE FROM guest_access');
    $gins = $pdo->prepare('INSERT INTO guest_access (module) VALUES (?)');
    foreach ($guest as $m) $gins->execute([$m]);
    $pdo->commit();
    audit('guest_access_update', 'guest_access', ['modules' => $guest]);
    $success = 'Visitor setting saved.';
}

if (($_GET['ok'] ?? '') === 'set') $success = 'Settings saved.';
$guestOn = array_flip(db()->query('SELECT module FROM guest_access')->fetchAll(PDO::FETCH_COLUMN));
page_head('Permissions', 'permissions');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Permissions</h1>
        <div class="page-subtitle">Only you can see this page. Tap an account and tick its permissions one by one.</div>
    </div>
</div>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<h2 class="up-sec-title">Accounts</h2>
<div class="ul-list">
    <?php foreach ($users as $u): $isOwner = (mb_strtolower((string)$u['username']) === $owner); ?>
    <a class="ul-row<?= $u['active'] ? '' : ' is-off' ?>" href="user.php?id=<?= (int)$u['id'] ?>#permissions">
        <span class="ul-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string)$u['username'], 0, 1))) ?></span>
        <span class="ul-main">
            <span class="ul-name"><?= e($u['username']) ?></span>
            <span class="ul-meta"><?= $isOwner ? 'You · all permissions on' : ($u['role'] === 'admin' ? 'Administrator' : 'Editor') ?><?= $u['active'] ? '' : ' · Inactive' ?></span>
        </span>
        <span class="ul-chev" aria-hidden="true">›</span>
    </a>
    <?php endforeach ?>
</div>

<h2 class="up-sec-title">Visitor who is not signed in</h2>
<p class="up-note">Visitors see only the ticked sections. Adding, editing, deleting, downloading and uploading are never open to visitors.</p>
<form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <div class="up-card">
        <?php foreach (GUEST_MODULES as $m => $label): ?>
        <label class="up-row">
            <span class="up-row-text"><?= e(t($label)) ?> <span class="up-row-sub">Can view</span></span>
            <input type="checkbox" class="up-tick" name="g[<?= e($m) ?>]" value="1" <?= isset($guestOn[$m]) ? 'checked' : '' ?>>
        </label>
        <?php endforeach ?>
    </div>
    <div class="up-actions"><button type="submit" class="btn btn-primary">Save</button></div>
</form>

<h2 class="up-sec-title" id="settings">Site settings</h2>
<?php if (!pk_https()): ?>
<div class="alert alert-error">The site is not open over HTTPS right now, so passkeys do not work and stay hidden even when this is on.</div>
<?php endif ?>
<form method="post">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="site_settings">
    <div class="up-card">
        <label class="up-row up-row--tall">
            <span class="up-row-text">Passkey sign-in <span class="up-row-sub">When on, passkeys can be added from Profile and the sign-in page shows &quot;Sign in with a passkey&quot;. Password sign-in is always available.</span></span>
            <input type="checkbox" class="up-tick" name="passkey_on" value="1" <?= get_setting('passkey_enabled', '1') === '1' ? 'checked' : '' ?>>
        </label>
        <?php if ($davOn): // This setting is not shown at all while WebDAV is off ?>
        <label class="up-row up-row--tall">
            <span class="up-row-text">Copy version backups to WebDAV <span class="up-row-sub">The file and database backups taken while a version is applied also go to WebDAV. If copying fails, the update still goes ahead.</span></span>
            <input type="checkbox" class="up-tick" name="webdav_backup_on" value="1" <?= get_setting('webdav_version_backup', '1') === '1' ? 'checked' : '' ?>>
        </label>
        <?php endif ?>
    </div>
    <div class="up-actions"><button type="submit" class="btn btn-primary">Save</button></div>
</form>

<?php page_foot(); ?>
