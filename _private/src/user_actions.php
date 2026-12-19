<?php
declare(strict_types=1);

/**
 * Adding / editing / deleting users. Shared by admin.php (list) and user.php (one user).
 * Returns: [errors, success message, id of the affected user (0 if deleted)].
 */
function user_post_actions(): array {
    $canAdmin = (($_SESSION['role'] ?? '') === 'admin') || is_room_owner();
    $roleOf = function (int $id): string {
        $st = db()->prepare('SELECT role FROM users WHERE id=?');
        $st->execute([$id]);
        return (string)$st->fetchColumn();
    };

    $errors  = [];
    $success = '';
    $action  = $_POST['action'] ?? '';
    $uid     = 0;
    csrf_check();

    // 1. Add a new user (e-mail and phone optional)
    // The owner's account can be changed only by the owner; otherwise another admin
    // could change the owner's name/password and reach the hidden pages (Permissions, Deleted items).
    $targetIsOwner = fn(int $id): bool => $id > 0 && $id === owner_id();

    if ($action === 'add_user') {
        require_can('users', 'add');
        $username = trim((string)($_POST['username'] ?? ''));
        $email    = trim((string)($_POST['email'] ?? '')) ?: null;
        $phone    = trim((string)($_POST['phone'] ?? '')) ?: null;
        $pass     = (string)($_POST['password'] ?? '');
        $role     = (string)($_POST['role'] ?? 'editor');

        if ($username === '') $errors[] = 'The username cannot be empty.';
        if (owner_name_reserved($username)) $errors[] = 'This username cannot be used.';
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'The email address you entered is not valid.';
        }
        if (strlen($pass) < 5) $errors[] = 'The password must be at least 5 characters.';
        if (!in_array($role, ['admin', 'editor'], true) || ($role === 'admin' && !$canAdmin)) $errors[] = 'Invalid user role.';
        // Username, e-mail and phone are interchangeable at sign-in, so none of them may exist on another account
        foreach (['Username' => $username, 'Email' => $email, 'Phone' => $phone] as $label => $val) {
            if (login_identifier_taken($val)) $errors[] = t('%s (%s) is used by another account.', t($label), $val);
        }

        if (empty($errors)) {
            try {
                $hash = password_hash($pass, PASSWORD_DEFAULT);
                $st = db()->prepare("INSERT INTO users (username, email, phone, pass_hash, role, active) VALUES (?, ?, ?, ?, ?, 1)");
                $st->execute([$username, $email, $phone, $hash, $role]);
                $newId = (int)db()->lastInsertId();

                audit('user_add', 'users', ['new_uid' => $newId, 'username' => $username, 'email' => $email, 'phone' => $phone, 'role' => $role]);
                $success = t('User «%s» created successfully.', $username);
            } catch (\PDOException $ex) {
                if ($ex->getCode() == 23000) {
                    $errors[] = 'This username or email address is already registered.';
                } else {
                    error_log('User update error: ' . $ex->getMessage());
                    $errors[] = 'An error occurred while saving.';
                }
            }
        }
    }

    // 2. Edit a user
    if ($action === 'edit_user') {
        require_can('users', 'edit');
        $uid      = (int)($_POST['uid'] ?? 0);
        $username = trim((string)($_POST['username'] ?? ''));
        $email    = trim((string)($_POST['email'] ?? '')) ?: null;
        $phone    = trim((string)($_POST['phone'] ?? '')) ?: null;
        $role     = (string)($_POST['role'] ?? 'editor');
        $active   = isset($_POST['active']) ? 1 : 0;
        $pass     = (string)($_POST['password'] ?? '');

        if ($uid < 1) $errors[] = 'Invalid user ID.';
        if ($targetIsOwner($uid) && !is_room_owner()) $errors[] = 'Only the account owner can edit this account.';
        if (owner_name_reserved($username)) $errors[] = 'This username cannot be used.';
        if ($username === '') $errors[] = 'The username cannot be empty.';
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'The email address you entered is not valid.';
        }
        if (!in_array($role, ['admin', 'editor'], true) || ($role === 'admin' && !$canAdmin)) $errors[] = 'Invalid role.';
        if (!$canAdmin && $roleOf($uid) === 'admin') $errors[] = 'Invalid user.';

        // An admin cannot deactivate their own account
        if ($uid === (int)$_SESSION['uid'] && $active === 0) {
            $errors[] = 'You cannot deactivate your own administrator account.';
        }
        if (($role !== 'admin' || $active === 0) && is_last_active_admin($uid)) {
            $errors[] = 'This is the last active administrator. Add another administrator first.';
        }
        foreach (['Username' => $username, 'Email' => $email, 'Phone' => $phone] as $label => $val) {
            if (login_identifier_taken($val, $uid)) $errors[] = t('%s (%s) is used by another account.', t($label), $val);
        }
        if ($pass !== '' && strlen($pass) < 5) $errors[] = 'The new password must be at least 5 characters.';

        if ($targetIsOwner($uid) && ($role !== 'admin' || $active === 0)) $errors[] = 'The owner account must stay an active administrator. Hand over the ownership first.';

        if (empty($errors)) {
            try {
                if ($targetIsOwner($uid)) owner_pin(); // a rename must not lose the ownership
                if ($pass !== '') {
                    if (strlen($pass) < 5) {
                        $errors[] = 'The new password must be at least 5 characters.';
                    } else {
                        $hash = password_hash($pass, PASSWORD_DEFAULT);
                        db()->prepare("UPDATE users SET username=?, email=?, phone=?, pass_hash=?, role=?, active=? WHERE id=?")
                            ->execute([$username, $email, $phone, $hash, $role, $active, $uid]);
                        if ($uid === (int)$_SESSION['uid']) $_SESSION['pw'] = pw_mark($hash);
                        audit('user_edit', 'users', ['uid' => $uid, 'username' => $username, 'password_reset' => true]);
                    }
                } else {
                    db()->prepare("UPDATE users SET username=?, email=?, phone=?, role=?, active=? WHERE id=?")
                        ->execute([$username, $email, $phone, $role, $active, $uid]);
                    audit('user_edit', 'users', ['uid' => $uid, 'username' => $username]);
                }

                if (empty($errors)) {
                    $success = t('User «%s» updated successfully.', $username);
                }
            } catch (\PDOException $ex) {
                if ($ex->getCode() == 23000) {
                    $errors[] = 'This username or email address is used by another user.';
                } else {
                    error_log('User update error: ' . $ex->getMessage());
                    $errors[] = 'An error occurred while saving.';
                }
            }
        }
    }

    // 3. Delete a user
    if ($action === 'delete_user') {
        require_can('users', 'del');
        $uid = (int)($_POST['uid'] ?? 0);
        $refCount = 0;
        if ($uid === (int)$_SESSION['uid']) {
            $errors[] = 'You cannot delete your own administrator account.';
        } elseif ($uid < 1) {
            $errors[] = 'Invalid user.';
        } elseif ($targetIsOwner($uid) || (!$canAdmin && $roleOf($uid) === 'admin')) {
            $errors[] = 'This account cannot be deleted.';
        } elseif (is_last_active_admin($uid)) {
            $errors[] = 'The last active administrator cannot be deleted.';
        } else {
            // Deleting a user also deleted their incident reports and report requests from the database (ON DELETE CASCADE)
            $refSt = db()->prepare("SELECT (SELECT COUNT(*) FROM incidents WHERE reported_by=?) + (SELECT COUNT(*) FROM reports WHERE requested_by=?)");
            $refSt->execute([$uid, $uid]);
            $refCount = (int)$refSt->fetchColumn();
        }
        if (empty($errors) && $refCount > 0) {
            $errors[] = "This user has $refCount fault/report records, and deleting the user deletes them too. Edit the user and deactivate the account instead.";
        } elseif (empty($errors)) {
            $uSt = db()->prepare("SELECT username FROM users WHERE id=?");
            $uSt->execute([$uid]);
            $uname = $uSt->fetchColumn() ?: t('User');

            db()->prepare("DELETE FROM users WHERE id=?")->execute([$uid]);
            audit('user_delete', 'users', ['deleted_uid' => $uid, 'username' => $uname]);
            $success = t('User «%s» was deleted from the system.', $uname);
        }
    }

    return [$errors, $success, $action === 'delete_user' && $errors === [] ? 0 : (int)($uid ?: ($newId ?? 0))];
}
