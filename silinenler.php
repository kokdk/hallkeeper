<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';

secure_start();
// Ziyaretçi dahil yetkisi olmayana sade 404 (giriş sayfasına yönlendirmek sayfanın varlığını belli ederdi)
// Gizli sayfa: yalnız room_manager hesabı görür; diğerlerine yokmuş gibi davran.
if (!is_room_owner()) not_found();

$errors = [];
$success = '';
$kind = (string)($_GET['tur'] ?? '');
if (!isset(TRASH_KINDS[$kind])) $kind = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    if (($_POST['action'] ?? '') === 'restore') {
        $err = trash_restore($id);
        $err ? $errors[] = $err : $success = 'Kayıt geri alındı.';
        if (!$err) audit('trash_restore', 'trash', ['id' => $id]);
    } elseif (($_POST['action'] ?? '') === 'purge') {
        trash_purge($id);
        audit('trash_purge', 'trash', ['id' => $id]);
        $success = 'Kayıt kalıcı olarak silindi.';
    }
}

$st = db()->prepare('SELECT t.id, t.kind, t.title, t.deleted_at, u.username FROM trash t LEFT JOIN users u ON u.id = t.deleted_by'
    . ($kind ? ' WHERE t.kind = ?' : '') . ' ORDER BY t.deleted_at DESC, t.id DESC LIMIT 500');
$st->execute($kind ? [$kind] : []);
$items = $st->fetchAll();
$counts = db()->query('SELECT kind, COUNT(*) FROM trash GROUP BY kind')->fetchAll(PDO::FETCH_KEY_PAIR);

page_head('Silinenler', 'silinenler');
?>
<div class="page-heading">
    <div>
        <h1 class="page-title">Silinenler</h1>
        <div class="page-subtitle">Silinen kayıtlar burada durur. Geri alabilir ya da kalıcı silebilirsiniz.</div>
    </div>
</div>

<?php if ($success): ?><div class="alert alert-success"><?= e(t($success)) ?></div><?php endif ?>
<?php foreach ($errors as $err): ?><div class="alert alert-error"><?= e(t($err)) ?></div><?php endforeach ?>

<nav class="trash-chips" aria-label="Tür filtresi">
    <a href="silinenler.php" class="<?= $kind === '' ? 'active' : '' ?>">Tümü (<?= array_sum($counts) ?>)</a>
    <?php foreach (TRASH_KINDS as $k => [, $label]): ?>
        <a href="silinenler.php?tur=<?= $k ?>" class="<?= $kind === $k ? 'active' : '' ?>"><?= e(t($label)) ?> (<?= (int)($counts[$k] ?? 0) ?>)</a>
    <?php endforeach ?>
</nav>

<div class="card">
<?php if (!$items): ?>
    <p style="color: var(--text-secondary); margin: 0;">Burada silinmiş kayıt yok.</p>
<?php else: ?>
    <div style="overflow-x:auto"><table class="se-table">
        <thead><tr><th>Tür</th><th>Başlık</th><th>Silen</th><th>Tarih</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($items as $t): ?>
            <tr>
                <td data-label="Tür"><span class="chip chip-grey chip-sm"><?= e(TRASH_KINDS[$t['kind']][1] ?? $t['kind']) ?></span></td>
                <td data-label="Başlık"><?= e($t['title']) ?></td>
                <td data-label="Silen"><?= e($t['username'] ?? '—') ?></td>
                <td data-label="Tarih"><?= e(date('d.m.Y H:i', strtotime($t['deleted_at']))) ?></td>
                <td>
                    <form method="post" class="trash-actions">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                        <button class="btn btn-secondary btn-sm" name="action" value="restore">Geri al</button>
                        <button class="btn btn-danger btn-sm" name="action" value="purge" onclick="return confirm('Bu kayıt kalıcı olarak silinsin mi? Bu işlem geri alınamaz.')">Kalıcı sil</button>
                    </form>
                </td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
<?php endif ?>
</div>
<?php page_foot();
