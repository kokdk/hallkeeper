<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';

secure_start();
// Plain 404 for anyone without permission, visitors included (a redirect to the sign-in page would reveal that the page exists)
// Hidden page: only the room_manager account sees it; for others, act as if it did not exist.
if (!is_room_owner()) not_found();

$errors = [];
$success = '';
$kind = (string)($_GET['kind'] ?? '');
if (!isset(TRASH_KINDS[$kind])) $kind = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $id = (int)($_POST['id'] ?? 0);
    if (($_POST['action'] ?? '') === 'restore') {
        $err = trash_restore($id);
        $err ? $errors[] = $err : $success = 'Record restored.';
        if (!$err) audit('trash_restore', 'trash', ['id' => $id]);
    } elseif (($_POST['action'] ?? '') === 'purge') {
        trash_purge($id);
        audit('trash_purge', 'trash', ['id' => $id]);
        $success = 'Record deleted permanently.';
    }
}

$st = db()->prepare('SELECT t.id, t.kind, t.title, t.deleted_at, u.username FROM trash t LEFT JOIN users u ON u.id = t.deleted_by'
    . ($kind ? ' WHERE t.kind = ?' : '') . ' ORDER BY t.deleted_at DESC, t.id DESC LIMIT 500');
$st->execute($kind ? [$kind] : []);
$items = $st->fetchAll();
$counts = db()->query('SELECT kind, COUNT(*) FROM trash GROUP BY kind')->fetchAll(PDO::FETCH_KEY_PAIR);

page_head('Deleted', 'deleted');
?>
<div class="page-heading">
    <div>
        <h1 class="page-title">Deleted</h1>
        <div class="page-subtitle">Deleted records stay here. You can restore them or delete them permanently.</div>
    </div>
</div>

<?php if ($success): ?><div class="alert alert-success"><?= e(t($success)) ?></div><?php endif ?>
<?php foreach ($errors as $err): ?><div class="alert alert-error"><?= e(t($err)) ?></div><?php endforeach ?>

<nav class="trash-chips" aria-label="Type filter">
    <a href="deleted.php" class="<?= $kind === '' ? 'active' : '' ?>">All (<?= array_sum($counts) ?>)</a>
    <?php foreach (TRASH_KINDS as $k => [, $label]): ?>
        <a href="deleted.php?kind=<?= $k ?>" class="<?= $kind === $k ? 'active' : '' ?>"><?= e(t($label)) ?> (<?= (int)($counts[$k] ?? 0) ?>)</a>
    <?php endforeach ?>
</nav>

<div class="card">
<?php if (!$items): ?>
    <p style="color: var(--text-secondary); margin: 0;">There are no deleted records here.</p>
<?php else: ?>
    <div style="overflow-x:auto"><table class="se-table">
        <thead><tr><th>Type</th><th>Title</th><th>Deleted by</th><th>Date</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($items as $t): ?>
            <tr>
                <td data-label="Type"><span class="chip chip-grey chip-sm"><?= e(t(TRASH_KINDS[$t['kind']][1] ?? $t['kind'])) ?></span></td>
                <td data-label="Title"><?= e($t['title']) ?></td>
                <td data-label="Deleted by"><?= e($t['username'] ?? '—') ?></td>
                <td data-label="Date"><?= e(date('d.m.Y H:i', strtotime($t['deleted_at']))) ?></td>
                <td>
                    <form method="post" class="trash-actions">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                        <button class="btn btn-secondary btn-sm" name="action" value="restore">Restore</button>
                        <button class="btn btn-danger btn-sm" name="action" value="purge" onclick="return confirm('Delete this record permanently? This cannot be undone.')">Delete permanently</button>
                    </form>
                </td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table></div>
<?php endif ?>
</div>
<?php page_foot();
