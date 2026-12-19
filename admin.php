<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';

secure_start();
// Plain 404 for anyone without permission, visitors included (a redirect to the sign-in page would reveal that the page exists)
require_view('users');
require __DIR__ . '/_private/src/user_actions.php';
// Someone who is not an admin (and sees this page by permission) cannot create an admin account.
$canAdmin = (($_SESSION['role'] ?? '') === 'admin') || is_room_owner();

$errors  = [];
$success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    [$errors, $success, $id] = user_post_actions();
    // After a user is added the settings page opens directly (permissions are there)
    if ($errors === [] && $id > 0 && ($_POST['action'] ?? '') === 'add_user') {
        header('Location: user.php?id=' . $id . '&new=1');
        exit;
    }
}

// List the users
$users = db()->query("SELECT id, username, role, active FROM users ORDER BY active DESC, role, username")->fetchAll();

page_head('User Management', 'admin');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">User Management</h1>
        <div class="page-subtitle"><?= count($users) ?> accounts</div>
    </div>
    <?php if (can('users', 'add')): ?>
    <button class="btn btn-primary" type="button" id="openAddUserBtn">
        + New User
    </button>
    <?php endif ?>
</div>

<?php if ($success || isset($_GET['deleted'])): ?>
    <div class="alert alert-success"><?= e(t($success ?: 'User deleted.')) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<div class="ul-list">
    <?php foreach ($users as $u): $me = ((int)$u['id'] === (int)$_SESSION['uid']); ?>
    <a class="ul-row<?= $u['active'] ? '' : ' is-off' ?>" href="user.php?id=<?= (int)$u['id'] ?>">
        <span class="ul-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string)$u['username'], 0, 1))) ?></span>
        <span class="ul-main">
            <span class="ul-name"><?= e($u['username']) ?><?php if ($me): ?> <span class="chip chip-sm chip-blue">You</span><?php endif ?></span>
            <span class="ul-meta"><?= $u['role'] === 'admin' ? 'Administrator' : 'Editor' ?><?= $u['active'] ? '' : ' · Inactive' ?></span>
        </span>
        <span class="ul-chev" aria-hidden="true">›</span>
    </a>
    <?php endforeach ?>
</div>
<p class="ul-hint"><?= is_room_owner() ? 'Tap a user to see their settings and permissions.' : 'Tap a user to see their settings.' ?></p>

<?php if (can('users', 'add')): ?>
<!-- ── Dialog 1: Add a new user ── -->
<div class="modal-backdrop" id="addUserModal">
    <div class="modal-box">
        <div class="modal-header">
            <h3 class="modal-title">Add New User</h3>
            <button class="modal-close-btn" type="button" id="closeAddUserModal">&times;</button>
        </div>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="add_user">

            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label" for="add_username">Username * (for signing in)</label>
                    <input type="text" class="form-control" id="add_username" name="username" placeholder="E.g. ahmet_k or editor1" required>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="add_phone">Phone Number <span style="font-weight:normal;color:var(--text-tertiary);">(Optional)</span></label>
                        <input type="tel" class="form-control" id="add_phone" name="phone" placeholder="05xx xxx xx xx">
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="add_email">Email Address <span style="font-weight:normal;color:var(--text-tertiary);">(Optional)</span></label>
                        <input type="email" class="form-control" id="add_email" name="email" placeholder="example@hall.com">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="add_pass">Initial Password * (At least 5 characters)</label>
                    <input type="password" class="form-control" id="add_pass" name="password" minlength="5" placeholder="Set a password" required>
                </div>

                <div class="form-group">
                    <label class="form-label" for="add_role">Permission Role</label>
                    <select class="form-select" id="add_role" name="role">
                        <option value="editor">Editor (Adds/edits classes, reports faults and requests reports)</option>
                        <?php if ($canAdmin): ?><option value="admin">Administrator (Full access, manages users, approves reports)</option><?php endif ?>
                    </select>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelAddUser">Cancel</button>
                <button type="submit" class="btn btn-primary">Save User</button>
            </div>
        </form>
    </div>
</div>

<?php endif ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Add dialog
    const addModal = document.getElementById('addUserModal');
    const openAddBtn = document.getElementById('openAddUserBtn');
    const closeAddBtn = document.getElementById('closeAddUserModal');
    const cancelAddBtn = document.getElementById('btnCancelAddUser');

    if (openAddBtn) openAddBtn.addEventListener('click', function () { addModal.classList.add('show'); });
    if (addModal && <?= isset($_GET['add']) ? 'true' : 'false' ?>) addModal.classList.add('show'); // from the Permissions page
    if (closeAddBtn) closeAddBtn.addEventListener('click', function () { addModal.classList.remove('show'); });
    if (cancelAddBtn) cancelAddBtn.addEventListener('click', function () { addModal.classList.remove('show'); });

});
</script>

<?php page_foot(); ?>
