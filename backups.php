<?php
declare(strict_types=1);

// Past backups: only views and downloads the yedekler/ folder on WebDAV (no deleting, no uploading). Only for the owner and people with the backups tick.
require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require_once __DIR__ . '/_private/src/webdav.php';
require_once __DIR__ . '/_private/src/sync_service.php';

secure_start();
require_login();
if (!can('versions', 'backup')) not_found();

// Only the backup's own layout is accepted: YYYY / MM-Month / DD-MM-YYYY (one more folder in backups before v19: veritabani|site-dosyalari). ".." or any other path is impossible.
const BK_DIR_RE  = '#^(\d{4}(/\d{2}-[A-Za-z]+(/\d{2}-\d{2}-\d{4}(/(veritabani|site-dosyalari))?)?)?)?$#';
const BK_FILE_RE = '#^[A-Za-z0-9][A-Za-z0-9._-]{0,150}$#';

$dav = new WebDavClient();
$p = trim((string)($_REQUEST['p'] ?? ''), '/');
if (!preg_match(BK_DIR_RE, $p)) not_found();

// Download: POST + CSRF; the file must be in this folder's listing (the size comes from there)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $f = (string)($_POST['f'] ?? '');
    $list = $dav->listDir('yedekler/' . $p);
    if (!preg_match(BK_FILE_RE, $f) || substr_count($p, '/') < 2 || !isset($list[$f]) || $list[$f]['dir']) not_found();
    $rel = $p . '/' . $f;
    audit('backup_download', 'backups', ['file' => $rel]);
    append_general_log('BACKUP_DOWNLOAD', (string)($_SESSION['username'] ?? ''), "Backup downloaded: $rel");
    while (ob_get_level()) ob_end_clean();
    set_time_limit(0);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $f . '"');
    header('Content-Length: ' . $list[$f]['size']);
    header('Cache-Control: no-store');
    $dav->streamFile('yedekler/' . $rel);
    exit;
}

$items = $dav->isEnabled() ? $dav->listDir('yedekler' . ($p === '' ? '' : '/' . $p)) : null;
$size = fn(int $b) => $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : ($b >= 1024 ? round($b / 1024) . ' KB' : $b . ' B');

page_head('Past backups', 'versions');
?>
<div class="page-heading">
    <div>
        <h1 class="page-title">Past backups</h1>
        <div class="page-subtitle">Nightly backups on WebDAV. View and download only; nothing can be deleted from this page.</div>
    </div>
</div>

<p class="up-note">
    <a href="versions.php">Versions</a> ›
    <a href="backups.php">All backups</a>
    <?php $acc = ''; foreach ($p === '' ? [] : explode('/', $p) as $seg): $acc .= ($acc === '' ? '' : '/') . $seg; ?>
        › <a href="backups.php?p=<?= e(rawurlencode($acc)) ?>"><?= e($seg) ?></a>
    <?php endforeach ?>
</p>

<div class="up-card">
<?php if (!$dav->isEnabled()): ?>
    <div class="up-row"><span class="up-row-text">WebDAV is off. Turn it on in the WebDAV settings.</span></div>
<?php elseif ($items === null): ?>
    <div class="up-row"><span class="up-row-text">This folder could not be read (no backup yet, or WebDAV could not be reached).</span></div>
<?php elseif (!$items): ?>
    <div class="up-row"><span class="up-row-text">This folder is empty.</span></div>
<?php else: foreach (array_reverse($items, true) as $name => $it):
    $child = ($p === '' ? '' : $p . '/') . $name;
    if ($it['dir']) { if (!preg_match(BK_DIR_RE, $child)) continue; ?>
    <a class="up-row" href="backups.php?p=<?= e(rawurlencode($child)) ?>">
        <span class="up-row-text">📁 <?= e((string)$name) ?></span><span class="ul-chev" aria-hidden="true">›</span>
    </a>
    <?php } elseif (substr_count($p, '/') >= 2 && preg_match(BK_FILE_RE, (string)$name)) { ?>
    <form method="post" class="up-row">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="p" value="<?= e($p) ?>">
        <input type="hidden" name="f" value="<?= e((string)$name) ?>">
        <span class="up-row-text"><?= e((string)$name) ?><span class="up-row-sub"><?= e($size($it['size'])) ?></span></span>
        <button type="submit" class="btn btn-secondary btn-sm">Download</button>
    </form>
    <?php } endforeach; endif ?>
</div>
<?php page_foot();
