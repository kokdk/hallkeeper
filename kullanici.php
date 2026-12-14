<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/user_actions.php';

secure_start();
// Ziyaretçi dahil yetkisi olmayana sade 404
require_view('users');

$id = (int)($_GET['id'] ?? 0);
$load = function () use ($id) {
    $st = db()->prepare('SELECT id, username, email, phone, role, active, created_at FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch();
};
$u = $load();
if (!$u) not_found();

$ownerName = mb_strtolower(trim((string)(cfg()['room_manager'] ?? '')));
$isOwnerTarget = $ownerName !== '' && mb_strtolower((string)$u['username']) === $ownerName;
$canAdmin = (($_SESSION['role'] ?? '') === 'admin') || is_room_owner();
$me = ((int)$u['id'] === (int)$_SESSION['uid']);
// Dokunulamayan hesapta form hiç gösterilmez (sahip hesabı, yönetici olmayana yönetici hesabı)
$touchable = !($isOwnerTarget && !is_room_owner()) && ($canAdmin || $u['role'] !== 'admin');
$showPerms = is_room_owner(); // yetkiler yalnız sahibe görünür

$errors  = [];
$success = isset($_GET['yeni']) ? 'Kullanıcı oluşturuldu. Yetkilerini aşağıdan seçebilirsiniz.' : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save_perms') {
        csrf_check();
        if (!$showPerms || $isOwnerTarget) not_found(); // sahibin yetkileri kapatılamaz
        $posted = (array)($_POST['p'] ?? []);
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM user_permissions WHERE user_id = ?')->execute([$id]);
        $ins = $pdo->prepare('INSERT INTO user_permissions (user_id, perm, allowed) VALUES (?, ?, ?)');
        foreach (PERM_MODULES as $m => [, $acts]) {
            foreach ($acts as $a) {
                $want = isset($posted["$m.$a"]);
                // Yalnız varsayılandan farklı olan saklanır; varsayılan değişirse eski davranış korunur.
                if ($want !== perm_default("$m.$a", (string)$u['role'])) $ins->execute([$id, "$m.$a", (int)$want]);
            }
        }
        $pdo->commit();
        audit('permissions_update', 'user_permissions', ['uid' => $id, 'username' => $u['username']]);
        $success = 'Yetkiler kaydedildi.';
    } elseif (in_array($action, ['edit_user', 'delete_user'], true) && (int)($_POST['uid'] ?? 0) === $id) {
        [$errors, $success] = user_post_actions();
        if ($errors === [] && $action === 'delete_user') {
            header('Location: admin.php?silindi=1');
            exit;
        }
        $u = $load() ?: $u;
    } else {
        not_found();
    }
}

$rows = $showPerms ? user_perm_rows($id) : [];
$ACT = ['view' => 'Görebilir', 'add' => 'Ekleyebilir', 'edit' => 'Düzenleyebilir', 'del' => 'Silebilir', 'use' => 'Kullanabilir'];
$roleName = $u['role'] === 'admin' ? 'Yönetici' : 'Editör';

page_head((string)$u['username'], 'admin');
?>

<a class="inc-back" href="admin.php">‹ Kullanıcılar</a>

<div class="up-head">
    <span class="ul-avatar ul-avatar-lg" aria-hidden="true"><?= e(mb_strtoupper(mb_substr((string)$u['username'], 0, 1))) ?></span>
    <div class="up-head-text">
        <h1 class="page-title"><?= e($u['username']) ?></h1>
        <div class="up-chips">
            <span class="chip chip-sm <?= $u['role'] === 'admin' ? 'chip-blue' : 'chip-grey' ?>"><?= $roleName ?></span>
            <span class="chip chip-sm <?= $u['active'] ? 'chip-green' : 'chip-red' ?>"><?= $u['active'] ? 'Aktif' : 'Pasif' ?></span>
            <?php if ($me): ?><span class="chip chip-sm chip-blue">Siz</span><?php endif ?>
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
    <h2 class="up-sec-title">Hesap bilgileri</h2>
    <?php if ($touchable && can('users', 'edit')): ?>
    <form method="post" class="up-card up-form">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="edit_user">
        <input type="hidden" name="uid" value="<?= (int)$u['id'] ?>">
        <div class="form-group">
            <label class="form-label" for="f_username">Kullanıcı adı</label>
            <input type="text" class="form-control" id="f_username" name="username" value="<?= e($u['username']) ?>" required>
        </div>
        <div class="form-row-2 form-row">
            <div class="form-group">
                <label class="form-label" for="f_phone">Telefon <span class="up-opt">(isteğe bağlı)</span></label>
                <input type="tel" class="form-control" id="f_phone" name="phone" value="<?= e($u['phone'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label class="form-label" for="f_email">E-posta <span class="up-opt">(isteğe bağlı)</span></label>
                <input type="email" class="form-control" id="f_email" name="email" value="<?= e($u['email'] ?? '') ?>">
            </div>
        </div>
        <div class="form-group">
            <label class="form-label" for="f_role">Rol</label>
            <select class="form-select" id="f_role" name="role">
                <option value="editor" <?= $u['role'] === 'editor' ? 'selected' : '' ?>>Editör</option>
                <?php if ($canAdmin): ?><option value="admin" <?= $u['role'] === 'admin' ? 'selected' : '' ?>>Yönetici</option><?php endif ?>
            </select>
        </div>
        <label class="up-row">
            <span class="up-row-text">Hesap aktif <span class="up-row-sub">Kapalıysa giriş yapamaz</span></span>
            <input type="checkbox" class="up-tick" name="active" value="1" <?= $u['active'] ? 'checked' : '' ?>>
        </label>
        <div class="form-group up-pass">
            <label class="form-label" for="f_pass">Yeni şifre <span class="up-opt">(boş bırakılırsa değişmez)</span></label>
            <input type="password" class="form-control" id="f_pass" name="password" minlength="5" autocomplete="new-password">
        </div>
        <div class="up-actions"><button type="submit" class="btn btn-primary">Kaydet</button></div>
    </form>
    <?php else: ?>
    <div class="up-card">
        <div class="up-row"><span class="up-row-text">Telefon</span><span class="up-val"><?= e($u['phone'] ?: '—') ?></span></div>
        <div class="up-row"><span class="up-row-text">E-posta</span><span class="up-val"><?= e($u['email'] ?: '—') ?></span></div>
    </div>
    <?php endif ?>
</section>

<?php if ($showPerms): ?>
<section class="up-sec" id="yetkiler">
    <h2 class="up-sec-title">Yetkiler</h2>
    <?php if ($isOwnerTarget): ?>
        <div class="up-card"><div class="up-row"><span class="up-row-text">Bu hesap sizin. Tüm bölümler her zaman açıktır.</span></div></div>
    <?php else: ?>
    <p class="up-note">İşaretli olan bölümü görür ve o işi yapabilir. "Görebilir" kapalıysa o bölüm bu kişiye hiç gösterilmez.</p>
    <form method="post" id="permForm">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_perms">
        <?php foreach (PERM_MODULES as $m => [$label, $acts]): ?>
        <div class="up-card up-mod" data-mod="<?= e($m) ?>">
            <div class="up-mod-title"><?= e(t($label)) ?></div>
            <?php foreach ($acts as $a): $on = $rows["$m.$a"] ?? perm_default("$m.$a", (string)$u['role']); ?>
            <label class="up-row">
                <span class="up-row-text"><?= $ACT[$a] ?></span>
                <input type="checkbox" class="up-tick" name="p[<?= e("$m.$a") ?>]" value="1" data-act="<?= $a ?>" <?= $on ? 'checked' : '' ?>>
            </label>
            <?php endforeach ?>
        </div>
        <?php endforeach ?>
        <div class="up-actions up-sticky"><button type="submit" class="btn btn-primary">Yetkileri kaydet</button></div>
    </form>
    <?php endif ?>
</section>
<?php endif ?>

<?php if ($touchable && can('users', 'del') && !$me): ?>
<section class="up-sec">
    <form method="post" class="up-card up-danger" onsubmit="return confirm('«<?= e($u['username']) ?>» kullanıcısını silmek istediğinize emin misiniz?');">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="delete_user">
        <input type="hidden" name="uid" value="<?= (int)$u['id'] ?>">
        <span class="up-row-text">Kullanıcıyı sil <span class="up-row-sub">Geri alınamaz. Kaydı olan hesabı silmek yerine pasife alın.</span></span>
        <button type="submit" class="btn btn-danger btn-sm">Sil</button>
    </form>
</section>
<?php endif ?>

<script>
// "Görebilir" kapalıyken aynı bölümdeki diğer satırlar soluk görünür (sunucu zaten izin vermez)
document.querySelectorAll('.up-mod').forEach(function (mod) {
    var view = mod.querySelector('[data-act="view"]');
    if (!view) return;
    var sync = function () { mod.classList.toggle('is-hidden-mod', !view.checked); };
    view.addEventListener('change', sync); sync();
});
</script>

<?php page_foot(); ?>
