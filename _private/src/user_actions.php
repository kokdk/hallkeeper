<?php
declare(strict_types=1);

/**
 * Kullanıcı ekleme / düzenleme / silme. admin.php (liste) ve kullanici.php (tek kullanıcı) ortak kullanır.
 * Dönüş: [hatalar, başarı mesajı, işlem yapılan kullanıcı id'si (silindiyse 0)].
 */
function user_post_actions(): array {
    $canAdmin = (($_SESSION['role'] ?? '') === 'admin') || is_room_owner();
    $ownerName = mb_strtolower(trim((string)(cfg()['room_manager'] ?? '')));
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

    // 1. Yeni Kullanıcı Ekle (E-posta ve Telefon Opsiyonel)
    // Sahip (room_manager) hesabını yalnız sahibin kendisi değiştirebilir; aksi halde başka bir yönetici
    // sahibin adını/şifresini değiştirip gizli sayfalara (Yetkiler, Silinenler) geçebilirdi.
    $targetIsOwner = function (int $id) use ($ownerName): bool {
        if ($ownerName === '') return false;
        $st = db()->prepare('SELECT username FROM users WHERE id=?');
        $st->execute([$id]);
        return mb_strtolower((string)$st->fetchColumn()) === $ownerName;
    };

    if ($action === 'add_user') {
        require_can('users', 'add');
        $username = trim((string)($_POST['username'] ?? ''));
        $email    = trim((string)($_POST['email'] ?? '')) ?: null;
        $phone    = trim((string)($_POST['phone'] ?? '')) ?: null;
        $pass     = (string)($_POST['password'] ?? '');
        $role     = (string)($_POST['role'] ?? 'editor');

        if ($username === '') $errors[] = 'Kullanıcı adı boş bırakılamaz.';
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Girdiğiniz e-posta adresi geçerli değil.';
        }
        if (strlen($pass) < 5) $errors[] = 'Şifre en az 5 karakter olmalıdır.';
        if (!in_array($role, ['admin', 'editor'], true) || ($role === 'admin' && !$canAdmin)) $errors[] = 'Geçersiz kullanıcı rolü.';
        // Girişte kullanıcı adı, e-posta ve telefon birbirinin yerine geçtiği için hiçbiri başka hesapta olmamalı
        foreach (['Kullanıcı adı' => $username, 'E-posta' => $email, 'Telefon' => $phone] as $label => $val) {
            if (login_identifier_taken($val)) $errors[] = t('%s (%s) başka bir hesapta kullanılıyor.', t($label), $val);
        }

        if (empty($errors)) {
            try {
                $hash = password_hash($pass, PASSWORD_DEFAULT);
                $st = db()->prepare("INSERT INTO users (username, email, phone, pass_hash, role, active) VALUES (?, ?, ?, ?, ?, 1)");
                $st->execute([$username, $email, $phone, $hash, $role]);
                $newId = (int)db()->lastInsertId();

                audit('user_add', 'users', ['new_uid' => $newId, 'username' => $username, 'email' => $email, 'phone' => $phone, 'role' => $role]);
                $success = t('«%s» kullanıcısı başarıyla oluşturuldu.', $username);
            } catch (\PDOException $ex) {
                if ($ex->getCode() == 23000) {
                    $errors[] = 'Bu kullanıcı adı veya e-posta adresi sistemde zaten kayıtlı.';
                } else {
                    error_log('Kullanici guncelleme hatasi: ' . $ex->getMessage());
                    $errors[] = 'Kayıt sırasında bir hata oluştu.';
                }
            }
        }
    }

    // 2. Kullanıcı Düzenle
    if ($action === 'edit_user') {
        require_can('users', 'edit');
        $uid      = (int)($_POST['uid'] ?? 0);
        $username = trim((string)($_POST['username'] ?? ''));
        $email    = trim((string)($_POST['email'] ?? '')) ?: null;
        $phone    = trim((string)($_POST['phone'] ?? '')) ?: null;
        $role     = (string)($_POST['role'] ?? 'editor');
        $active   = isset($_POST['active']) ? 1 : 0;
        $pass     = (string)($_POST['password'] ?? '');

        if ($uid < 1) $errors[] = 'Geçersiz kullanıcı ID.';
        if ($targetIsOwner($uid) && !is_room_owner()) $errors[] = 'Bu hesabı yalnız hesabın sahibi düzenleyebilir.';
        if (!is_room_owner() && $ownerName !== '' && mb_strtolower($username) === $ownerName) $errors[] = 'Bu kullanıcı adı kullanılamaz.';
        if ($username === '') $errors[] = 'Kullanıcı adı boş bırakılamaz.';
        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Girdiğiniz e-posta adresi geçerli değil.';
        }
        if (!in_array($role, ['admin', 'editor'], true) || ($role === 'admin' && !$canAdmin)) $errors[] = 'Geçersiz rol.';
        if (!$canAdmin && $roleOf($uid) === 'admin') $errors[] = 'Geçersiz kullanıcı.';

        // Admin kendi hesabını pasife alamaz
        if ($uid === (int)$_SESSION['uid'] && $active === 0) {
            $errors[] = 'Kendi yönetici hesabınızı pasif duruma getiremezsiniz.';
        }
        if (($role !== 'admin' || $active === 0) && is_last_active_admin($uid)) {
            $errors[] = 'Sistemdeki son aktif yönetici bu. Önce başka bir yönetici tanımlayın.';
        }
        foreach (['Kullanıcı adı' => $username, 'E-posta' => $email, 'Telefon' => $phone] as $label => $val) {
            if (login_identifier_taken($val, $uid)) $errors[] = t('%s (%s) başka bir hesapta kullanılıyor.', t($label), $val);
        }
        if ($pass !== '' && strlen($pass) < 5) $errors[] = 'Yeni şifre en az 5 karakter olmalıdır.';

        if (empty($errors)) {
            try {
                if ($pass !== '') {
                    if (strlen($pass) < 5) {
                        $errors[] = 'Yeni şifre en az 5 karakter olmalıdır.';
                    } else {
                        $hash = password_hash($pass, PASSWORD_DEFAULT);
                        db()->prepare("UPDATE users SET username=?, email=?, phone=?, pass_hash=?, role=?, active=? WHERE id=?")
                            ->execute([$username, $email, $phone, $hash, $role, $active, $uid]);
                        audit('user_edit', 'users', ['uid' => $uid, 'username' => $username, 'password_reset' => true]);
                    }
                } else {
                    db()->prepare("UPDATE users SET username=?, email=?, phone=?, role=?, active=? WHERE id=?")
                        ->execute([$username, $email, $phone, $role, $active, $uid]);
                    audit('user_edit', 'users', ['uid' => $uid, 'username' => $username]);
                }

                if (empty($errors)) {
                    $success = t('«%s» kullanıcısı başarıyla güncellendi.', $username);
                }
            } catch (\PDOException $ex) {
                if ($ex->getCode() == 23000) {
                    $errors[] = 'Bu kullanıcı adı veya e-posta adresi başka bir kullanıcı tarafından kullanılıyor.';
                } else {
                    error_log('Kullanici guncelleme hatasi: ' . $ex->getMessage());
                    $errors[] = 'Kayıt sırasında bir hata oluştu.';
                }
            }
        }
    }

    // 3. Kullanıcı Sil
    if ($action === 'delete_user') {
        require_can('users', 'del');
        $uid = (int)($_POST['uid'] ?? 0);
        $refCount = 0;
        if ($uid === (int)$_SESSION['uid']) {
            $errors[] = 'Kendi yönetici hesabınızı silemezsiniz.';
        } elseif ($uid < 1) {
            $errors[] = 'Geçersiz kullanıcı.';
        } elseif ($targetIsOwner($uid) || (!$canAdmin && $roleOf($uid) === 'admin')) {
            $errors[] = 'Bu hesap silinemez.';
        } elseif (is_last_active_admin($uid)) {
            $errors[] = 'Sistemdeki son aktif yönetici silinemez.';
        } else {
            // Kullanıcı silinince bildirdiği arızalar ve rapor talepleri de veritabanından siliniyordu (ON DELETE CASCADE)
            $refSt = db()->prepare("SELECT (SELECT COUNT(*) FROM incidents WHERE reported_by=?) + (SELECT COUNT(*) FROM reports WHERE requested_by=?)");
            $refSt->execute([$uid, $uid]);
            $refCount = (int)$refSt->fetchColumn();
        }
        if (empty($errors) && $refCount > 0) {
            $errors[] = "Bu kullanıcının $refCount adet arıza/rapor kaydı var; silinirse bu kayıtlar da silinir. Bunun yerine kullanıcıyı düzenleyip pasife alın.";
        } elseif (empty($errors)) {
            $uSt = db()->prepare("SELECT username FROM users WHERE id=?");
            $uSt->execute([$uid]);
            $uname = $uSt->fetchColumn() ?: t('Kullanıcı');

            db()->prepare("DELETE FROM users WHERE id=?")->execute([$uid]);
            audit('user_delete', 'users', ['deleted_uid' => $uid, 'username' => $uname]);
            $success = t('«%s» kullanıcısı sistemden silindi.', $uname);
        }
    }

    return [$errors, $success, $action === 'delete_user' && $errors === [] ? 0 : (int)($uid ?: ($newId ?? 0))];
}
