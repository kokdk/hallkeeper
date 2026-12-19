<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/passkey.php';
require __DIR__ . '/_private/src/webdav.php';

secure_start();
// Plain 404 for anyone without permission, visitors included (a redirect to the sign-in page would reveal that the page exists)
// Hidden page: only the owner account sees it; for others, act as if it did not exist.
if (!is_room_owner()) not_found();

$success = '';
$errors = [];
$newCode = '';
$users = db()->query("SELECT id, username, role, active FROM users ORDER BY active DESC, role, username")->fetchAll();
$davOn = (new WebDavClient())->isEnabled();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'site_settings') {
        $on = !empty($_POST['passkey_on']);
        set_setting('passkey_enabled', $on ? '1' : '0');
        audit('passkey_setting', 'settings', ['enabled' => $on]);
        foreach (['report_approval', 'push_enabled'] as $key) {
            $on = !empty($_POST[$key]);
            set_setting($key, $on ? '1' : '0');
            audit($key . '_setting', 'settings', ['enabled' => $on]);
        }
        if ($davOn) { // The row is hidden while WebDAV is off; a setting that was not sent must not change
            $on = !empty($_POST['webdav_backup_on']);
            set_setting('webdav_version_backup', $on ? '1' : '0');
            audit('webdav_version_backup_setting', 'settings', ['enabled' => $on]);
        }
        header('Location: permissions.php?ok=set#settings');
        exit;
    }
    if ($action === 'owner_offer') {
        $err = owner_transfer_offer((int)($_POST['to'] ?? 0), (string)($_POST['to_name'] ?? ''), (string)($_POST['password'] ?? ''));
        if ($err === '') { header('Location: permissions.php?ok=offer#owner'); exit; }
        $errors[] = $err;
    } elseif ($action === 'owner_cancel') {
        owner_transfer_cancel();
        header('Location: permissions.php?ok=cancel#owner');
        exit;
    } elseif ($action === 'recovery_code') {
        if (confirm_password((string)($_POST['password'] ?? ''))) {
            $newCode = owner_recovery_new();
            audit('owner_recovery_new', 'users');
        } else {
            $errors[] = 'Your current password is wrong, or too many attempts were made.';
        }
    } else {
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
}

$success = ['set' => 'Settings saved.', 'offer' => 'The offer was sent. Nothing changes until it is accepted.', 'cancel' => 'The offer was withdrawn.'][$_GET['ok'] ?? ''] ?? $success;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $errors) $success = '';
$transfer = owner_transfer();
$admins = array_filter($users, fn($u) => $u['role'] === 'admin' && $u['active'] && (int)$u['id'] !== owner_id());
$hasCode = (string)get_setting('owner_recovery_hash', '') !== '';
$guestOn = array_flip(db()->query('SELECT module FROM guest_access')->fetchAll(PDO::FETCH_COLUMN));
page_head('Permissions', 'permissions');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Permissions</h1>
        <div class="page-subtitle">Only you can see this page. Tap an account and tick its permissions one by one.</div>
    </div>
    <a class="btn btn-primary" href="admin.php?add=1">+ New User</a>
</div>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>
<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>
<?php if ($newCode !== ''): ?>
    <?php recovery_code_box($newCode) ?>
<?php endif ?>

<h2 class="up-sec-title">Accounts</h2>
<div class="ul-list">
    <?php foreach ($users as $u): $isOwner = (int)$u['id'] === owner_id(); ?>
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
        <label class="up-row up-row--tall">
            <span class="up-row-text">Report approval <span class="up-row-sub">When on, a requested report waits for an administrator. When off, everyone who can request a report downloads it at once. You can also let one person through with a tick in their permissions.</span></span>
            <input type="checkbox" class="up-tick" name="report_approval" value="1" <?= get_setting('report_approval', '1') === '1' ? 'checked' : '' ?>>
        </label>
        <label class="up-row up-row--tall">
            <span class="up-row-text">Phone notifications <span class="up-row-sub">When on, people who can approve reports may turn on a phone notification for new requests. It shows no name and no hall.</span></span>
            <input type="checkbox" class="up-tick" name="push_enabled" value="1" <?= get_setting('push_enabled', '1') === '1' ? 'checked' : '' ?>>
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

<h2 class="up-sec-title" id="recovery">Recovery code</h2>
<p class="up-note">If you forget your password or your account is closed, this code lets you back in as the owner from the sign-in page. Keep it outside the panel and show it to nobody.</p>
<form method="post" action="permissions.php" class="up-card up-form">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="recovery_code">
    <p class="up-note ow-state"><?= $hasCode ? 'A recovery code is set. Making a new one cancels it.' : 'No recovery code yet.' ?></p>
    <div class="form-group">
        <label class="form-label" for="rc_pass">Your current password</label>
        <input type="password" class="form-control" id="rc_pass" name="password" autocomplete="current-password" required>
    </div>
    <div class="up-actions"><button type="submit" class="btn btn-primary">Create recovery code</button></div>
</form>

<h2 class="up-sec-title" id="owner">Hand over the ownership</h2>
<?php if ($transfer): ?>
<form method="post" class="up-card up-danger">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="owner_cancel">
    <span class="up-row-text"><?= t('Waiting for %s to accept.', e($transfer['to_name'])) ?> <span class="up-row-sub"><?= t('The offer ends on %s. You are still the owner.', date('d.m.Y H:i', (int)$transfer['at'] + OWNER_TRANSFER_DAYS * 86400)) ?></span></span>
    <button type="submit" class="btn btn-secondary btn-sm">Withdraw</button>
</form>
<?php elseif (owner_recovery_line() !== 0): ?>
<div class="alert alert-error">The owner_recovery line is still in config.php. Remove it; until then the ownership cannot be handed over.</div>
<?php elseif (!$admins): ?>
<p class="up-note">There is no other active administrator. Add one first.</p>
<?php else: ?>
<p class="up-note">The new owner gets these permissions, the deleted items and the versions. You stay an administrator. Nothing changes until they accept, and after that only they can give it back.</p>
<form method="post" class="up-card up-form" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="owner_offer">
    <div class="form-group">
        <label class="form-label" for="ow_to">New owner</label>
        <select class="form-select" id="ow_to" name="to" required>
            <option value="">Choose an administrator</option>
            <?php foreach ($admins as $u): ?><option value="<?= (int)$u['id'] ?>"><?= e($u['username']) ?></option><?php endforeach ?>
        </select>
    </div>
    <div class="form-group">
        <label class="form-label" for="ow_name">Type their username again</label>
        <input type="text" class="form-control" id="ow_name" name="to_name" autocapitalize="none" required>
    </div>
    <div class="form-group">
        <label class="form-label" for="ow_pass">Your current password</label>
        <input type="password" class="form-control" id="ow_pass" name="password" autocomplete="current-password" required>
    </div>
    <div class="up-actions"><button type="submit" class="btn btn-danger">Offer the ownership</button></div>
</form>
<?php endif ?>

<?php page_foot(); ?>
