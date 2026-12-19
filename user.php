<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/user_actions.php';

secure_start();
// Plain 404 for anyone without permission, visitors included
require_view('users');

$id = (int)($_GET['id'] ?? 0);
$load = function () use ($id) {
    $st = db()->prepare('SELECT id, username, email, phone, role, active, created_at FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch();
};
$u = $load();
if (!$u) not_found();

$isOwnerTarget = (int)$u['id'] === owner_id();
$canAdmin = (($_SESSION['role'] ?? '') === 'admin') || is_room_owner();
$me = ((int)$u['id'] === (int)$_SESSION['uid']);
// No form at all for an account that cannot be changed (the owner's, or an admin's for someone who is not an admin)
$touchable = !($isOwnerTarget && !is_room_owner()) && ($canAdmin || $u['role'] !== 'admin');
$showPerms = is_room_owner(); // permissions are visible to the owner only

$errors  = [];
$success = isset($_GET['new']) ? 'User created. You can choose their permissions below.' : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save_perms') {
        csrf_check();
        if (!$showPerms || $isOwnerTarget) not_found(); // the owner's permissions cannot be turned off
        $posted = (array)($_POST['p'] ?? []);
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM user_permissions WHERE user_id = ?')->execute([$id]);
        $ins = $pdo->prepare('INSERT INTO user_permissions (user_id, perm, allowed) VALUES (?, ?, ?)');
        foreach (PERM_MODULES as $m => [, $acts]) {
            foreach ($acts as $a) {
                $want = isset($posted["$m.$a"]);
                // Only what differs from the default is stored; if the default changes, the old behaviour is kept.
                if ($want !== perm_default("$m.$a", (string)$u['role'])) $ins->execute([$id, "$m.$a", (int)$want]);
            }
        }
        $pdo->commit();
        audit('permissions_update', 'user_permissions', ['uid' => $id, 'username' => $u['username']]);
        $success = 'Permissions saved.';
    } elseif (in_array($action, ['edit_user', 'delete_user'], true) && (int)($_POST['uid'] ?? 0) === $id) {
        [$errors, $success] = user_post_actions();
        if ($errors === [] && $action === 'delete_user') {
            header('Location: admin.php?deleted=1');
            exit;
        }
        $u = $load() ?: $u;
    } else {
        not_found();
    }
}

$rows = $showPerms ? user_perm_rows($id) : [];
$ACT = ['view' => 'Can view', 'add' => 'Can add', 'edit' => 'Can edit', 'del' => 'Can delete', 'use' => 'Can use',
    'direct' => 'Gets reports without approval', 'backup' => 'Can see the backups', 'restore' => 'Can go back to an older version', 'apply' => 'Can apply updates'];
$NOTE = ['versions.view' => 'When off, the other ticks here do not work either', 'versions.backup' => 'Backups hold the whole database. Tick it only for someone you fully trust.',
    'reports.direct' => 'The report is ready at once, with a password the panel makes'];
$roleName = $u['role'] === 'admin' ? 'Administrator' : 'Editor';

page_head((string)$u['username'], 'admin');
?>

<a class="inc-back" href="admin.php">‹ Users</a>

<div class="up-head">
    <span class="ul-avatar ul-avatar-lg" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string)$u['username'], 0, 1))) ?></span>
    <div class="up-head-text">
        <h1 class="page-title"><?= e($u['username']) ?></h1>
        <div class="up-chips">
            <span class="chip chip-sm <?= $u['role'] === 'admin' ? 'chip-blue' : 'chip-grey' ?>"><?= $roleName ?></span>
            <span class="chip chip-sm <?= $u['active'] ? 'chip-green' : 'chip-red' ?>"><?= $u['active'] ? 'Active' : 'Inactive' ?></span>
            <?php if ($me): ?><span class="chip chip-sm chip-blue">You</span><?php endif ?>
        </div>
    </div>
</div>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>
<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<section class="up-sec">
    <h2 class="up-sec-title">Account details</h2>
    <?php if ($touchable && can('users', 'edit')): ?>
    <form method="post" class="up-card up-form">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="edit_user">
        <input type="hidden" name="uid" value="<?= (int)$u['id'] ?>">
        <div class="form-group">
            <label class="form-label" for="f_username">Username</label>
            <input type="text" class="form-control" id="f_username" name="username" value="<?= e($u['username']) ?>" required>
        </div>
        <div class="form-row-2 form-row">
            <div class="form-group">
                <label class="form-label" for="f_phone">Phone <span class="up-opt">(optional)</span></label>
                <input type="tel" class="form-control" id="f_phone" name="phone" value="<?= e($u['phone'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="f_email">Email <span class="up-opt">(optional)</span></label>
                <input type="email" class="form-control" id="f_email" name="email" value="<?= e($u['email'] ?? '') ?>">
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="f_role">Role</label>
            <select class="form-select" id="f_role" name="role">
                <option value="editor" <?= $u['role'] === 'editor' ? 'selected' : '' ?>>Editor</option>
                <?php if ($canAdmin): ?><option value="admin" <?= $u['role'] === 'admin' ? 'selected' : '' ?>>Administrator</option><?php endif ?>
            </select>
        </div>
        <label class="up-row">
            <span class="up-row-text">Account active <span class="up-row-sub">Cannot sign in when off</span></span>
            <input type="checkbox" class="up-tick" name="active" value="1" <?= $u['active'] ? 'checked' : '' ?>>
        </label>
        <div class="form-group up-pass">
            <label class="form-label" for="f_pass">New password <span class="up-opt">(unchanged if left blank)</span></label>
            <input type="password" class="form-control" id="f_pass" name="password" minlength="5" autocomplete="new-password">
        </div>
        <div class="up-actions"><button type="submit" class="btn btn-primary">Save</button></div>
    </form>
    <?php else: ?>
    <div class="up-card">
        <div class="up-row"><span class="up-row-text">Phone</span><span class="up-val"><?= e($u['phone'] ?: '—') ?></span></div>
        <div class="up-row"><span class="up-row-text">Email</span><span class="up-val"><?= e($u['email'] ?: '—') ?></span></div>
    </div>
    <?php endif ?>
</section>

<?php if ($showPerms): ?>
<section class="up-sec" id="permissions">
    <h2 class="up-sec-title">Permissions</h2>
    <?php if ($isOwnerTarget): ?>
        <div class="up-card"><div class="up-row"><span class="up-row-text">This is your account. All sections are always open.</span></div></div>
    <?php else: ?>
    <p class="up-note">Sees the ticked section and can do that job. If &quot;Can view&quot; is off, the section is never shown to this person.</p>
    <form method="post" id="permForm">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_perms">
        <?php foreach (PERM_MODULES as $m => [$label, $acts]): ?>
        <div class="up-card up-mod" data-mod="<?= e($m) ?>">
            <div class="up-mod-title"><?= e(t($label)) ?></div>
            <?php foreach ($acts as $a): $on = $rows["$m.$a"] ?? perm_default("$m.$a", (string)$u['role']); ?>
            <label class="up-row">
                <span class="up-row-text"><?= $ACT[$a] ?><?php if (isset($NOTE["$m.$a"])): ?> <span class="up-row-sub"><?= $NOTE["$m.$a"] ?></span><?php endif ?></span>
                <input type="checkbox" class="up-tick" name="p[<?= e("$m.$a") ?>]" value="1" data-act="<?= $a ?>" <?= $on ? 'checked' : '' ?>>
            </label>
            <?php endforeach ?>
        </div>
        <?php endforeach ?>
        <div class="up-actions up-sticky"><button type="submit" class="btn btn-primary">Save permissions</button></div>
    </form>
    <?php endif ?>
</section>
<?php endif ?>

<?php if ($touchable && can('users', 'del') && !$me): ?>
<section class="up-sec">
    <form method="post" class="up-card up-danger" onsubmit="return confirm('Are you sure you want to delete the user «<?= e($u['username']) ?>»?');">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="delete_user">
        <input type="hidden" name="uid" value="<?= (int)$u['id'] ?>">
        <span class="up-row-text">Delete user <span class="up-row-sub">This cannot be undone. Deactivate an account that has records instead of deleting it.</span></span>
        <button type="submit" class="btn btn-danger btn-sm">Delete</button>
    </form>
</section>
<?php endif ?>

<script>
// While "Can view" is off, the other rows of the section look muted (the server refuses them anyway)
document.querySelectorAll('.up-mod').forEach(function (mod) {
    var view = mod.querySelector('[data-act="view"]');
    if (!view) return;
    var sync = function () { mod.classList.toggle('is-hidden-mod', !view.checked); };
    view.addEventListener('change', sync); sync();
});
</script>

<?php page_foot(); ?>
