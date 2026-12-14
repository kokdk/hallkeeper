<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';

secure_start();
// Ziyaretçi dahil yetkisi olmayana sade 404 (giriş sayfasına yönlendirmek sayfanın varlığını belli ederdi)
require_view('users');
require __DIR__ . '/_private/src/user_actions.php';
// Yönetici olmayan (yetkiyle bu sayfayı gören) kişi yönetici hesabı veremez.
$canAdmin = (($_SESSION['role'] ?? '') === 'admin') || is_room_owner();

$errors  = [];
$success = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    [$errors, $success, $id] = user_post_actions();
    // Yeni kullanıcı eklenince doğrudan ayar sayfası açılır (yetkiler orada)
    if ($errors === [] && $id > 0 && ($_POST['action'] ?? '') === 'add_user') {
        header('Location: kullanici.php?id=' . $id . '&yeni=1');
        exit;
    }
}

// Kullanıcıları Listele
$users = db()->query("SELECT id, username, role, active FROM users ORDER BY active DESC, role, username")->fetchAll();

page_head('Kullanıcı Yönetimi', 'admin');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Kullanıcı Yönetimi</h1>
        <div class="page-subtitle"><?= count($users) ?> hesap</div>
    </div>
    <?php if (can('users', 'add')): ?>
    <button class="btn btn-primary" type="button" id="openAddUserBtn">
        + Yeni Kullanıcı
    </button>
    <?php endif ?>
</div>

<?php if ($success || isset($_GET['silindi'])): ?>
    <div class="alert alert-success"><?= e(t($success ?: 'Kullanıcı silindi.')) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<div class="ul-list">
    <?php foreach ($users as $u): $me = ((int)$u['id'] === (int)$_SESSION['uid']); ?>
    <a class="ul-row<?= $u['active'] ? '' : ' is-off' ?>" href="kullanici.php?id=<?= (int)$u['id'] ?>">
        <span class="ul-avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string)$u['username'], 0, 1))) ?></span>
        <span class="ul-main">
            <span class="ul-name"><?= e($u['username']) ?><?php if ($me): ?> <span class="chip chip-sm chip-blue">Siz</span><?php endif ?></span>
            <span class="ul-meta"><?= $u['role'] === 'admin' ? 'Yönetici' : 'Editör' ?><?= $u['active'] ? '' : ' · Pasif' ?></span>
        </span>
        <span class="ul-chev" aria-hidden="true">›</span>
    </a>
    <?php endforeach ?>
</div>
<p class="ul-hint"><?= is_room_owner() ? 'Ayarlarını ve yetkilerini görmek için bir kullanıcıya dokunun.' : 'Ayarlarını görmek için bir kullanıcıya dokunun.' ?></p>

<?php if (can('users', 'add')): ?>
<!-- ── Modal 1: Yeni Kullanıcı Ekle ── -->
<div class="modal-backdrop" id="addUserModal">
    <div class="modal-box">
        <div class="modal-header">
            <h3 class="modal-title">Yeni Kullanıcı Ekle</h3>
            <button class="modal-close-btn" type="button" id="closeAddUserModal">&times;</button>
        </div>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="add_user">

            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label" for="add_username">Kullanıcı Adı * (Giriş için)</label>
                    <input type="text" class="form-control" id="add_username" name="username" placeholder="Örn: ahmet_k veya editor1" required>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="add_phone">Telefon Numarası <span style="font-weight:normal;color:var(--text-tertiary);">(İsteğe bağlı)</span></label>
                        <input type="tel" class="form-control" id="add_phone" name="phone" placeholder="05xx xxx xx xx">
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="add_email">E-posta Adresi <span style="font-weight:normal;color:var(--text-tertiary);">(İsteğe bağlı)</span></label>
                        <input type="email" class="form-control" id="add_email" name="email" placeholder="ornek@salon.com">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="add_pass">Başlangıç Şifresi * (En az 5 karakter)</label>
                    <input type="password" class="form-control" id="add_pass" name="password" minlength="5" placeholder="Şifre belirleyin" required>
                </div>

                <div class="form-group">
                    <label class="form-label" for="add_role">Yetki Rolü</label>
                    <select class="form-select" id="add_role" name="role">
                        <option value="editor">Editör (Ders ekler/düzenler, arıza ve rapor bildirir)</option>
                        <?php if ($canAdmin): ?><option value="admin">Yönetici (Tam yetkili, kullanıcı yönetir, rapor onaylar)</option><?php endif ?>
                    </select>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelAddUser">İptal</button>
                <button type="submit" class="btn btn-primary">Kullanıcıyı Kaydet</button>
            </div>
        </form>
    </div>
</div>

<?php endif ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Ekle Modal
    const addModal = document.getElementById('addUserModal');
    const openAddBtn = document.getElementById('openAddUserBtn');
    const closeAddBtn = document.getElementById('closeAddUserModal');
    const cancelAddBtn = document.getElementById('btnCancelAddUser');

    if (openAddBtn) openAddBtn.addEventListener('click', function () { addModal.classList.add('show'); });
    if (closeAddBtn) closeAddBtn.addEventListener('click', function () { addModal.classList.remove('show'); });
    if (cancelAddBtn) cancelAddBtn.addEventListener('click', function () { addModal.classList.remove('show'); });

});
</script>

<?php page_foot(); ?>
