<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/passkey.php';

secure_start();
require_login();

$uid = (int)$_SESSION['uid'];
$errors = [];
$success = '';
$mustChange = !empty($_SESSION['must_change_pw']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($mustChange && $action !== 'change_password') $action = '';

    if ($action === 'update_profile') {
        $username = trim((string)($_POST['username'] ?? ''));
        $phone    = trim((string)($_POST['phone'] ?? '')) ?: null;
        $email    = trim((string)($_POST['email'] ?? '')) ?: null;

        if ($username === '') {
            $errors[] = 'The username cannot be empty.';
        } elseif (mb_strlen($username) < 3) {
            $errors[] = 'The username must be at least 3 characters.';
        }

        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Enter a valid email address.';
        }

        if (empty($errors)) {
            try {
                // Username / e-mail / phone are interchangeable at sign-in; none of them may exist on another account
                if (login_identifier_taken($username, $uid) || login_identifier_taken($email, $uid) || login_identifier_taken($phone, $uid)) {
                    $errors[] = 'This username, email or phone is used by another account.';
                } elseif (owner_name_reserved($username)) {
                    $errors[] = 'This username cannot be used.';
                } else {
                    if (is_room_owner()) owner_pin(); // a rename must not lose the ownership
                    $up = db()->prepare("UPDATE users SET username = ?, email = ?, phone = ? WHERE id = ?");
                    $up->execute([$username, $email, $phone, $uid]);

                    // Refresh the session details right away
                    $_SESSION['username'] = $username;
                    if ($email) $_SESSION['email'] = $email;

                    audit('profile_update', 'users', ['uid' => $uid, 'username' => $username, 'phone' => $phone, 'email' => $email]);
                    $success = 'Your profile details were updated successfully.';
                }
            } catch (\PDOException $ex) {
                if ($ex->getCode() == 23000) {
                    $errors[] = 'This username or email already exists.';
                } else {
                    error_log('DB error: ' . $ex->getMessage()); $errors[] = 'An error occurred while saving.';
                }
            }
        }
    } elseif ($action === 'change_password') {
        $current_pass = (string)($_POST['current_password'] ?? '');
        $new_pass     = (string)($_POST['new_password'] ?? '');
        $confirm_pass = (string)($_POST['confirm_password'] ?? '');

        if ($current_pass === '') {
            $errors[] = 'Please enter your current password.';
        }
        if (strlen($new_pass) < 5) {
            $errors[] = 'The new password must be at least 5 characters.';
        }
        if ($new_pass !== $confirm_pass) {
            $errors[] = 'The new passwords you entered do not match.';
        }
        if (strcasecmp($new_pass, STARTER_LOGIN) === 0 || $new_pass === $current_pass) {
            $errors[] = 'The new password must differ from the starter password and the old one.';
        }

        if (empty($errors)) {
            $st = db()->prepare("SELECT pass_hash FROM users WHERE id=?");
            $st->execute([$uid]);
            $row = $st->fetch();

            if (!$row || !password_verify($current_pass, $row['pass_hash'])) {
                $errors[] = 'Your current password is wrong.';
            } else {
                change_password($uid, $new_pass);
                unset($_SESSION['must_change_pw']);
                $mustChange = false;
                $success = 'Your password was updated successfully.';
            }
        }
    } elseif ($action === 'owner_accept') {
        $err = owner_transfer_accept((string)($_POST['password'] ?? ''));
        if ($err === '') { header('Location: permissions.php'); exit; }
        $errors[] = $err;
    } elseif ($action === 'owner_decline') {
        owner_transfer_cancel();
        $success = 'You declined the offer.';
    } elseif ($action === 'delete_passkey') {
        pk_table();
        $del = db()->prepare('DELETE FROM passkeys WHERE id=? AND user_id=?');
        $del->execute([(int)($_POST['pk_id'] ?? 0), $uid]);
        if ($del->rowCount()) {
            audit('passkey_delete', 'users', ['uid' => $uid, 'pk_id' => (int)$_POST['pk_id']]);
            $success = 'Passkey deleted.';
        }
    }
}

// Fetch the current user details
$st = db()->prepare('SELECT id, username, email, phone, role, active, created_at FROM users WHERE id=?');
$st->execute([$uid]);
$user = $st->fetch() ?: [];
$passkeys = (pk_enabled() && can('passkey', 'use')) ? pk_list($uid) : null;

$offer = owner_transfer();
if ((int)($offer['to'] ?? 0) !== $uid) $offer = null;
// The last news about the ownership, shown once
$nSt = db()->prepare("SELECT message FROM notifications WHERE user_id=? AND type='owner_transfer' AND is_read=0 ORDER BY id DESC LIMIT 1");
$nSt->execute([$uid]);
$ownerNews = $offer ? '' : (string)$nSt->fetchColumn();
if (!$mustChange) mark_notifications_read($uid, ['owner_transfer']);

page_head('Account & Profile', 'profile');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Profile &amp; Security</h1>
        <div class="page-subtitle">Manage your username, phone and security settings</div>
    </div>
</div>

<?php if ($mustChange): ?>
    <div class="alert alert-error"><?= e(t('This is the starter account. Change your password to continue.')) ?></div>
<?php endif ?>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<?php if ($ownerNews !== ''): ?>
    <div class="alert alert-info"><?= e(t($ownerNews)) ?></div>
<?php endif ?>

<?php if ($offer && !$mustChange): ?>
<div class="card" id="owner" style="margin-bottom: 16px;">
    <h3 class="card-title-lg">Ownership of this panel</h3>
    <p class="pk-desc"><?= t('%s wants to hand the ownership over to you. The owner sets everyone\'s permissions, restores deleted items and applies updates.', e($offer['from_name'])) ?></p>
    <form method="post">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <div class="form-group">
            <label class="form-label" for="own_pass">Your current password</label>
            <input type="password" class="form-control" id="own_pass" name="password" autocomplete="current-password">
        </div>
        <button type="submit" class="btn btn-primary" name="action" value="owner_accept">Accept the ownership</button>
        <button type="submit" class="btn btn-secondary" name="action" value="owner_decline">Decline</button>
    </form>
</div>
<?php endif ?>

<?php if (push_allowed() && !$mustChange): ?>
<div class="card pk-card" id="pushCard">
    <h3 class="card-title-lg">Phone notifications</h3>
    <p class="pk-desc">Get a notification on this device when someone requests a report. It shows no name and no hall.</p>
    <p class="pk-desc" id="pushNo" hidden>This browser cannot show notifications here. On an iPhone, open the site in Safari, tap Share, then Add to Home Screen, and open it from the new icon.</p>
    <button type="button" class="btn btn-primary" id="pushOn" hidden>Turn on notifications</button>
    <button type="button" class="btn btn-secondary" id="pushTest" hidden>Send a test</button>
    <button type="button" class="btn btn-secondary" id="pushOff" hidden>Turn off</button>
    <div id="pushMsg" class="alert" role="status" hidden></div>
</div>
<?php endif ?>

<?php if ($passkeys !== null): ?>
<!-- Passkey card (at the top: easy to find) -->
<div class="card pk-card">
    <h3 class="card-title-lg">Passkey</h3>
    <p class="pk-desc">Sign in without a password, using Face ID, a fingerprint or your device lock.</p>

    <?php if ($passkeys): ?>
        <ul class="pk-list">
            <?php foreach ($passkeys as $pk): ?>
                <li>
                    <div class="pk-info">
                        <strong><?= e($pk['name']) ?></strong>
                        <span><?= t('Added: %s', date('d.m.Y', strtotime($pk['created_at']))) ?><?php if ($pk['last_used_at']): ?> · <?= t('Last used: %s', date('d.m.Y H:i', strtotime($pk['last_used_at']))) ?><?php endif ?></span>
                    </div>
                    <form method="post" onsubmit="return confirm(this.dataset.q)" data-q="<?= e(t('Delete this passkey?')) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete_passkey">
                        <input type="hidden" name="pk_id" value="<?= (int)$pk['id'] ?>">
                        <button type="submit" class="btn btn-secondary btn-sm">Delete</button>
                    </form>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>

    <form id="pkAddForm" class="pk-add" data-passkey hidden>
        <input type="text" class="form-control" name="pk_name" maxlength="60" placeholder="Name (e.g. iPhone)" aria-label="Passkey name">
        <button type="submit" class="btn btn-primary">Add passkey</button>
    </form>
    <div id="pkMsg" class="alert alert-error" hidden></div>
</div>
<script src="passkey.js?v=<?= file_exists(__DIR__ . '/passkey.js') ? filemtime(__DIR__ . '/passkey.js') : '1' ?>" defer></script>
<?php endif ?>

<div class="form-row-2 form-row" style="align-items: start;">
    <!-- 1. Profile details card (editable) -->
    <div class="card">
        <div class="card-header-flex">
            <h3 class="card-title-lg">Profile Details</h3>
            <span class="chip <?= ($user['role'] ?? '') === 'admin' ? 'chip-blue' : 'chip-grey' ?>">
                <?= ($user['role'] ?? '') === 'admin' ? 'Administrator' : 'Editor' ?>
            </span>
        </div>

        <form method="post" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="update_profile">

            <div class="form-group">
                <label class="form-label" for="prof_username">Username *</label>
                <input 
                    type="text" 
                    class="form-control" 
                    id="prof_username" 
                    name="username" 
                    value="<?= e($user['username'] ?? '') ?>" 
                    required 
                    minlength="3"
                >
            </div>

            <div class="form-group">
                <label class="form-label" for="prof_phone">Phone Number</label>
                <input 
                    type="tel" 
                    class="form-control" 
                    id="prof_phone" 
                    name="phone" 
                    value="<?= e($user['phone'] ?? '') ?>" 
                    placeholder="05XX XXX XX XX"
                >
            </div>

            <div class="form-group">
                <label class="form-label" for="prof_email">Email Address</label>
                <input 
                    type="email" 
                    class="form-control" 
                    id="prof_email" 
                    name="email" 
                    value="<?= e($user['email'] ?? '') ?>" 
                    placeholder="example@domain.com"
                >
            </div>

            <div class="form-group" style="margin-top: 4px;">
                <div style="font-size: 12px; color: var(--text-tertiary);">
                    Recorded: <?= !empty($user['created_at']) ? date('d.m.Y H:i', strtotime($user['created_at'])) : '-' ?>
                </div>
            </div>

            <button type="submit" class="btn btn-primary" style="margin-top: 8px; width: 100%;">
                Save
            </button>
        </form>
    </div>

    <!-- 2. Change password card -->
    <div class="card">
        <h3 class="card-title-lg" style="margin-bottom: 16px;">Change Password</h3>

        <form method="post" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="change_password">

            <div class="form-group">
                <label class="form-label" for="current_password">Current Password *</label>
                <input 
                    type="password" 
                    class="form-control" 
                    id="current_password" 
                    name="current_password" 
                    autocomplete="current-password" 
                    placeholder="Your current password" 
                    required
                >
            </div>

            <div class="form-group">
                <label class="form-label" for="new_password">New Password * (At least 5 characters)</label>
                <input 
                    type="password" 
                    class="form-control" 
                    id="new_password" 
                    name="new_password" 
                    autocomplete="new-password" 
                    minlength="5" 
                    placeholder="Your new password" 
                    required
                >
            </div>

            <div class="form-group">
                <label class="form-label" for="confirm_password">New Password (Again) *</label>
                <input 
                    type="password" 
                    class="form-control" 
                    id="confirm_password" 
                    name="confirm_password" 
                    autocomplete="new-password" 
                    minlength="5" 
                    placeholder="Confirm your new password" 
                    required
                >
            </div>

            <button type="submit" class="btn btn-secondary" style="margin-top: 8px; width: 100%;">
                Update Password
            </button>
        </form>
    </div>
</div>


<?php page_foot(); ?>
