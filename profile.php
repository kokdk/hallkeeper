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
            $errors[] = 'Kullanıcı adı boş bırakılamaz.';
        } elseif (mb_strlen($username) < 3) {
            $errors[] = 'Kullanıcı adı en az 3 karakterden oluşmalıdır.';
        }

        if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Geçerli bir e-posta adresi giriniz.';
        }

        if (empty($errors)) {
            try {
                // Girişte kullanıcı adı / e-posta / telefon birbirinin yerine geçer; hiçbiri başka hesapta olmamalı
                if (login_identifier_taken($username, $uid) || login_identifier_taken($email, $uid) || login_identifier_taken($phone, $uid)) {
                    $errors[] = 'Bu kullanıcı adı, e-posta veya telefon başka bir hesap tarafından kullanılıyor.';
                } else {
                    $up = db()->prepare("UPDATE users SET username = ?, email = ?, phone = ? WHERE id = ?");
                    $up->execute([$username, $email, $phone, $uid]);

                    // Oturum bilgilerini hemen tazele
                    $_SESSION['username'] = $username;
                    if ($email) $_SESSION['email'] = $email;

                    audit('profile_update', 'users', ['uid' => $uid, 'username' => $username, 'phone' => $phone, 'email' => $email]);
                    $success = 'Profil bilgileriniz başarıyla güncellendi.';
                }
            } catch (\PDOException $ex) {
                if ($ex->getCode() == 23000) {
                    $errors[] = 'Bu kullanıcı adı veya e-posta sistemde zaten mevcut.';
                } else {
                    error_log('DB hatasi: ' . $ex->getMessage()); $errors[] = 'Kayıt sırasında bir hata oluştu.';
                }
            }
        }
    } elseif ($action === 'change_password') {
        $current_pass = (string)($_POST['current_password'] ?? '');
        $new_pass     = (string)($_POST['new_password'] ?? '');
        $confirm_pass = (string)($_POST['confirm_password'] ?? '');

        if ($current_pass === '') {
            $errors[] = 'Lütfen mevcut şifrenizi giriniz.';
        }
        if (strlen($new_pass) < 5) {
            $errors[] = 'Yeni şifre en az 5 karakterden oluşmalıdır.';
        }
        if ($new_pass !== $confirm_pass) {
            $errors[] = 'Girdiğiniz yeni şifreler birbiriyle uyuşmuyor.';
        }
        if (strcasecmp($new_pass, STARTER_LOGIN) === 0 || $new_pass === $current_pass) {
            $errors[] = 'Yeni şifre, başlangıç şifresinden ve eski şifreden farklı olmalıdır.';
        }

        if (empty($errors)) {
            $st = db()->prepare("SELECT pass_hash FROM users WHERE id=?");
            $st->execute([$uid]);
            $row = $st->fetch();

            if (!$row || !password_verify($current_pass, $row['pass_hash'])) {
                $errors[] = 'Mevcut şifreniz hatalı.';
            } else {
                change_password($uid, $new_pass);
                unset($_SESSION['must_change_pw']);
                $mustChange = false;
                $success = 'Şifreniz başarıyla güncellendi.';
            }
        }
    } elseif ($action === 'delete_passkey') {
        pk_table();
        $del = db()->prepare('DELETE FROM passkeys WHERE id=? AND user_id=?');
        $del->execute([(int)($_POST['pk_id'] ?? 0), $uid]);
        if ($del->rowCount()) {
            audit('passkey_delete', 'users', ['uid' => $uid, 'pk_id' => (int)$_POST['pk_id']]);
            $success = 'Passkey silindi.';
        }
    }
}

// Güncel kullanıcı bilgilerini çek
$st = db()->prepare('SELECT id, username, email, phone, role, active, created_at FROM users WHERE id=?');
$st->execute([$uid]);
$user = $st->fetch() ?: [];
$passkeys = (pk_enabled() && can('passkey', 'use')) ? pk_list($uid) : null;

page_head('Hesap & Profil', 'profile');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Profil &amp; Güvenlik</h1>
        <div class="page-subtitle">Kullanıcı adı, telefon ve güvenlik ayarlarınızı yönetin</div>
    </div>
</div>

<?php if ($mustChange): ?>
    <div class="alert alert-error"><?= e(t('Bu başlangıç hesabıdır. Devam etmek için önce şifrenizi değiştirin.')) ?></div>
<?php endif ?>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<?php if ($passkeys !== null): ?>
<!-- Passkey Kartı (üstte: kolay bulunsun) -->
<div class="card pk-card">
    <h3 class="card-title-lg">Passkey</h3>
    <p class="pk-desc">Şifre yazmadan Face ID, parmak izi veya cihaz kilidiyle giriş yapın.</p>

    <?php if ($passkeys): ?>
        <ul class="pk-list">
            <?php foreach ($passkeys as $pk): ?>
                <li>
                    <div class="pk-info">
                        <strong><?= e($pk['name']) ?></strong>
                        <span><?= t('Eklendi: %s', date('d.m.Y', strtotime($pk['created_at']))) ?><?php if ($pk['last_used_at']): ?> · <?= t('Son kullanım: %s', date('d.m.Y H:i', strtotime($pk['last_used_at']))) ?><?php endif ?></span>
                    </div>
                    <form method="post" onsubmit="return confirm(this.dataset.q)" data-q="<?= e(t('Bu passkey silinsin mi?')) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete_passkey">
                        <input type="hidden" name="pk_id" value="<?= (int)$pk['id'] ?>">
                        <button type="submit" class="btn btn-secondary btn-sm">Sil</button>
                    </form>
                </li>
            <?php endforeach ?>
        </ul>
    <?php endif ?>

    <form id="pkAddForm" class="pk-add" data-passkey hidden>
        <input type="text" class="form-control" name="pk_name" maxlength="60" placeholder="Ad (ör. iPhone)" aria-label="Passkey adı">
        <button type="submit" class="btn btn-primary">Passkey ekle</button>
    </form>
    <div id="pkMsg" class="alert alert-error" hidden></div>
</div>
<script src="passkey.js?v=<?= file_exists(__DIR__ . '/passkey.js') ? filemtime(__DIR__ . '/passkey.js') : '1' ?>" defer></script>
<?php endif ?>

<div class="form-row-2 form-row" style="align-items: start;">
    <!-- 1. Profil Bilgileri Kartı (Düzenlenebilir) -->
    <div class="card">
        <div class="card-header-flex">
            <h3 class="card-title-lg">Profil Bilgileri</h3>
            <span class="chip <?= ($user['role'] ?? '') === 'admin' ? 'chip-blue' : 'chip-grey' ?>">
                <?= ($user['role'] ?? '') === 'admin' ? 'Yönetici' : 'Editör' ?>
            </span>
        </div>

        <form method="post" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="update_profile">

            <div class="form-group">
                <label class="form-label" for="prof_username">Kullanıcı Adı *</label>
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
                <label class="form-label" for="prof_phone">Telefon Numarası</label>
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
                <label class="form-label" for="prof_email">E-posta Adresi</label>
                <input 
                    type="email" 
                    class="form-control" 
                    id="prof_email" 
                    name="email" 
                    value="<?= e($user['email'] ?? '') ?>" 
                    placeholder="ornek@alanadi.com"
                >
            </div>

            <div class="form-group" style="margin-top: 4px;">
                <div style="font-size: 12px; color: var(--text-tertiary);">
                    Kayıt Tarihi: <?= !empty($user['created_at']) ? date('d.m.Y H:i', strtotime($user['created_at'])) : '-' ?>
                </div>
            </div>

            <button type="submit" class="btn btn-primary" style="margin-top: 8px; width: 100%;">
                Bilgileri Kaydet
            </button>
        </form>
    </div>

    <!-- 2. Şifre Değiştirme Kartı -->
    <div class="card">
        <h3 class="card-title-lg" style="margin-bottom: 16px;">Şifre Değiştir</h3>

        <form method="post" novalidate>
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="change_password">

            <div class="form-group">
                <label class="form-label" for="current_password">Mevcut Şifre *</label>
                <input 
                    type="password" 
                    class="form-control" 
                    id="current_password" 
                    name="current_password" 
                    autocomplete="current-password" 
                    placeholder="Mevcut şifreniz" 
                    required
                >
            </div>

            <div class="form-group">
                <label class="form-label" for="new_password">Yeni Şifre * (En az 5 karakter)</label>
                <input 
                    type="password" 
                    class="form-control" 
                    id="new_password" 
                    name="new_password" 
                    autocomplete="new-password" 
                    minlength="5" 
                    placeholder="Yeni şifreniz" 
                    required
                >
            </div>

            <div class="form-group">
                <label class="form-label" for="confirm_password">Yeni Şifre (Tekrar) *</label>
                <input 
                    type="password" 
                    class="form-control" 
                    id="confirm_password" 
                    name="confirm_password" 
                    autocomplete="new-password" 
                    minlength="5" 
                    placeholder="Yeni şifrenizi doğrulayın" 
                    required
                >
            </div>

            <button type="submit" class="btn btn-secondary" style="margin-top: 8px; width: 100%;">
                Şifreyi Güncelle
            </button>
        </form>
    </div>
</div>


<?php page_foot(); ?>
