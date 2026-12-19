<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/backup.php';

secure_start();
// Hidden page: the owner and people the owner ticked on the Permissions page; a plain 404 for others
require_login();
require_view('versions');
$canApply = can('versions', 'apply');
$canRestore = can('versions', 'restore');
$canBackup = can('versions', 'backup');

$reqFile = __DIR__ . '/_private/storage/surum_istek.json';
if (versions_install_updater()) audit('updater_install', 'versions', []);
$st = versions_state();
$commits = $st['commits'] ?? [];
$current = (string)($st['current'] ?? '');
$bySha = array_column($commits, null, 'sha');
$order = array_keys($bySha);
// Place of the version on the site in the list. When it is not there (nothing applied yet, or an older history), everything listed is newer.
$curIdx = array_search($current, $order, true);
if ($curIdx === false) $curIdx = count($order);
$success = '';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $sha = (string)($_POST['sha'] ?? '');
    if ($action === 'backup_now') {
        require_can('versions', 'backup');
        audit('backup_request', 'versions', []);
        if (backup_kick()) $success = 'Backup started. The result shows on this page in a few minutes.';
        else $errors[] = 'Could not start the backup: the server does not allow background jobs. The 03:00 nightly backup still runs.';
    } elseif ($action === 'cancel') {
        $waiting = is_file($reqFile) ? (json_decode((string)file_get_contents($reqFile), true) ?: []) : [];
        require_can('versions', ($waiting['kind'] ?? '') === 'rollback' ? 'restore' : 'apply');
        @unlink($reqFile);
        audit('version_request_cancel', 'versions', []);
        $success = 'The pending request was cancelled.';
    } elseif ($action === 'apply' && versions_busy() !== '') {
        $errors[] = 'An update is already running or queued. Try again when it finishes.';
    } elseif ($action === 'apply' && isset($bySha[$sha]) && $sha !== $current
              && array_search($sha, $order, true) < $curIdx && $sha !== $order[0]) {
        // An older version not applied yet: the newest contains them all, only that one is approved (also reached if a new version arrives during approval)
        $errors[] = 'A newer version replaced this one. Approve the newest version on the page; it includes all earlier ones.';
    } elseif ($action === 'apply' && isset($bySha[$sha]) && $sha !== $current) {
        $kind = array_search($sha, $order, true) > $curIdx ? 'rollback' : 'apply';
        require_can('versions', $kind === 'rollback' ? 'restore' : 'apply');
        // mode 'x' does not open an existing file: approvals from two tabs at once do not overwrite each other
        $fh = @fopen($reqFile, 'x');
        if (!$fh) {
            $errors[] = 'An update is already running or queued. Try again when it finishes.';
        } else {
        fwrite($fh, json_encode(['sha' => $sha, 'kind' => $kind, 'by' => $_SESSION['username'] ?? '', 'at' => date('c')]));
        fclose($fh);
        audit('version_request', 'versions', ['sha' => substr($sha, 0, 12), 'kind' => $kind]);
        $success = ($kind === 'rollback' ? 'Rollback' : 'Update') . (versions_kick()
            ? ' approved. The server is backing up first and applying it now.' : ' approved. The server will back up first and apply it within 5 minutes at most.');
        }
    } else {
        $errors[] = 'This version was not found.';
    }
}
$pending = is_file($reqFile) ? (json_decode((string)file_get_contents($reqFile), true) ?: null) : null;
$busy = versions_busy();
$prog = versions_progress();
$steps = ['check' => 'Checking the version', 'backup_files' => 'Backing up: files', 'backup_db' => 'Backing up: database',
          'extract' => 'Applying files', 'migrate' => 'Updating the database'];
// If the last job is older than 30 minutes the progress card is not shown (its result is under History)
$showProg = $busy === 'running' || ($busy === '' && $prog && time() - (int)strtotime((string)($prog['step_at'] ?? '')) < 1800);
$fmt = fn(string $iso) => $iso ? date('d.m.Y H:i', strtotime($iso)) : '—';
$statusWord = ['A' => 'added', 'M' => 'changed', 'D' => 'deleted', 'R' => 'moved'];

page_head('Versions', 'permissions');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Versions</h1>
        <div class="page-subtitle">Only the owner and the people the owner chose can see this page. A new version is never applied to the site until it is approved here; files and the database are backed up before each update.</div>
    </div>
</div>

<?php if ($success): ?><div class="alert alert-success"><?= e(t($success)) ?></div><?php endif ?>
<?php foreach ($errors as $err): ?><div class="alert alert-error"><?= e(t($err)) ?></div><?php endforeach ?>

<?php if ($canBackup): ?>
<?php $bk = backup_status(); $bkRun = !empty($bk['running_since']) && time() - (int)strtotime((string)$bk['running_since']) < 1800; $davOn = (new WebDavClient())->isEnabled(); ?>
<h2 class="up-sec-title">Nightly backup</h2>
<div class="up-card">
    <div class="up-row">
        <span class="up-row-text"><?php if ($bkRun): ?>Backup in progress…<?php elseif (empty($bk['at'])): ?>No backup yet. One is taken every night at 03:00.<?php else: ?>Last backup: <?= e($fmt((string)$bk['at'])) ?><?php endif ?>
            <?php if (!$bkRun && !empty($bk['at'])): ?><span class="up-row-sub"><?= e((string)($bk['folder'] ?? '')) ?> · <?= e((string)($bk['msg'] ?? '')) ?></span><?php endif ?>
            <?php if (!$davOn): ?><span class="up-row-sub">WebDAV is off, so no backup can be taken. Turn it on in the WebDAV settings.</span><?php endif ?></span>
        <?php if (!$bkRun && !empty($bk['at'])): ?><span class="chip chip-sm <?= !empty($bk['ok']) ? 'chip-green' : 'chip-red' ?>"><?= !empty($bk['ok']) ? 'OK' : 'Error' ?></span><?php endif ?>
    </div>
    <?php if (!$bkRun && $davOn): ?>
    <form method="post" class="up-row">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="backup_now">
        <span class="up-row-text"><span class="up-row-sub">The database (full and shareable) and the site files go to the backups folder on WebDAV. Backups are never deleted.</span></span>
        <button type="submit" class="btn btn-secondary btn-sm">Back up now</button>
    </form>
    <?php endif ?>
    <?php if ($davOn): ?><a class="up-row" href="backups.php"><span class="up-row-text">Past backups<span class="up-row-sub">Year, month and day folders; you can view and download the files.</span></span><span class="ul-chev" aria-hidden="true">›</span></a><?php endif ?>
</div>
<?php if ($bkRun): ?><script>setTimeout(function () { location.href = 'versions.php'; }, 15000);</script><?php endif ?>
<?php endif ?>

<?php if (!$st): ?>
    <div class="up-card"><div class="up-row"><span class="up-row-text">The update job on the server has not run yet. Check again in a few minutes.</span></div></div>
<?php else: ?>
    <?php if (!empty($st['error'])): ?><div class="alert alert-error">Could not reach the repository. Last check: <?= e($fmt((string)$st['checked_at'])) ?></div><?php endif ?>

    <?php if ($showProg): $cur = array_search($prog['step'] ?? '', array_keys($steps), true); $fin = !empty($prog['done']); $dav = (string)($prog['webdav'] ?? 'off'); ?>
    <h2 class="up-sec-title"><?= $busy === 'running' ? 'Update in progress' : 'Last update' ?></h2>
    <div class="up-card">
        <?php $vrCls = ['✓' => ' is-done', '⏳' => ' is-now', '✗' => ' is-fail', '⚠' => ' is-fail', '○' => ' is-later']; ?>
        <?php $i = 0; foreach ($steps as $label): $icon = ($fin && !empty($prog['ok'])) || ($cur !== false && $i < $cur) ? '✓'
            : ($cur === $i ? ($busy === 'running' ? '⏳' : '✗') : '○'); ?>
        <div class="up-row vr-step<?= $vrCls[$icon] ?>"><span class="vr-step-icon" aria-hidden="true"><?= $icon ?></span><span class="up-row-text"><?= $label ?></span></div>
        <?php $i++; endforeach ?>
        <?php if ($dav !== 'off'): ?>
        <?php $icon = ['running' => $busy === 'running' ? '⏳' : '✗', 'ok' => '✓'][$dav] ?? '⚠'; ?>
        <div class="up-row vr-step<?= $vrCls[$icon] ?>"><span class="vr-step-icon" aria-hidden="true"><?= $icon ?></span><span class="up-row-text"><?= $dav === 'error' ? 'The backup could not be copied to WebDAV. The backup on the server is kept.' : 'Copying the backup to WebDAV' ?></span></div>
        <?php endif ?>
        <div class="up-row vr-step vr-result<?= $busy === 'running' ? ' is-now' : ($fin && !empty($prog['ok']) ? ' is-done' : ' is-fail') ?>"><span class="up-row-text"><b><?= $busy === 'running' ? 'No other version can be approved until it finishes. This page refreshes by itself.'
            : ($fin && !empty($prog['ok']) ? 'Done.' : ($fin ? 'The update failed. See the History section for details.' : 'The update seems to have stopped halfway. Check the History section and the backups.')) ?></b></span></div>
    </div>
    <?php endif ?>
    <?php if ($busy !== ''): ?><script>setTimeout(function () { location.href = 'versions.php'; }, 10000);</script><?php endif ?>

    <?php if ($pending): ?>
    <form method="post" class="up-card up-danger">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="cancel">
        <span class="up-row-text">Approved, waiting to be applied: <?= e($bySha[$pending['sha'] ?? '']['subject'] ?? substr((string)($pending['sha'] ?? ''), 0, 7)) ?>
            <span class="up-row-sub">The server will back up first and apply it within 5 minutes at most.</span></span>
        <?php if (($pending['kind'] ?? '') === 'rollback' ? $canRestore : $canApply): ?><button type="submit" class="btn btn-secondary btn-sm">Cancel</button><?php endif ?>
    </form>
    <?php endif ?>

    <p class="up-note">Last check: <?= e($fmt((string)($st['checked_at'] ?? ''))) ?> · Current version: <?= $current ? e(substr($current, 0, 7)) : 'not yet applied from the repository' ?></p>

    <?php foreach ([['New versions', array_slice($commits, 0, $curIdx), 'apply'], ['Previous versions', array_slice($commits, $curIdx), 'rollback']] as [$title, $list, $mode]): if (!$list) continue; ?>
    <h2 class="up-sec-title"><?= $title ?></h2>
    <div class="ul-list">
        <?php foreach ($list as $i => $c): $isCur = $c['sha'] === $current;
            $replaced = $mode === 'apply' && $i > 0; // the newest version contains them all
            $next = $mode === 'apply' && $i === 0;   // the one to apply stands out like the notice on the home page
            // Versions undone by a rollback: between the current one and the target
            $undo = $mode === 'rollback' ? array_map(fn($x) => '• ' . $x['subject'], array_slice($commits, $curIdx, $i)) : [];
            $confirm = $mode === 'apply'
                ? t("Apply this version?\n\n%s\n\n%s files will change. A backup will be taken first.", $c['subject'], count($c['files']))
                : t("Roll back to this version?\n\nTo be reverted:\n%s\n\nDatabase changes are not reverted. A backup will be taken first.", implode("\n", $undo)); ?>
        <details class="vr-item<?= $replaced ? ' is-replaced' : ($next ? ' is-next' : '') ?>">
            <summary class="ul-row">
                <span class="ul-main">
                    <span class="ul-name"><?= e($c['subject']) ?></span>
                    <span class="ul-meta"><?= e($fmt($c['date'])) ?> · <?= e(substr($c['sha'], 0, 7)) ?><?= $isCur ? ' · <b>on the site now</b>' : '' ?><?= $replaced ? ' · ' . e(t('Replaced by a newer version')) : '' ?></span>
                </span>
                <span class="ul-chev" aria-hidden="true">›</span>
            </summary>
            <div class="vr-body">
                <?php if ($c['body'] !== ''): ?><div class="vr-notes"><?= nl2br(e($c['body'])) ?></div><?php endif ?>
                <ul class="vr-files">
                    <?php foreach ($c['files'] as $f): [$k, $path] = array_pad(preg_split('/\s+/', $f, 2), 2, ''); ?>
                        <li><span class="z-meta"><?= e(t($statusWord[$k[0]] ?? $k)) ?></span> <?= e($path) ?></li>
                    <?php endforeach ?>
                </ul>
                <?php if (!$isCur && !$replaced && $busy === '' && ($mode === 'apply' ? $canApply : $canRestore)): ?>
                <form method="post" onsubmit="return confirm(this.dataset.msg);" data-msg="<?= e($confirm) ?>">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="apply">
                    <input type="hidden" name="sha" value="<?= e($c['sha']) ?>">
                    <button type="submit" class="btn <?= $mode === 'apply' ? 'btn-primary' : 'btn-secondary' ?> btn-sm"><?= $mode === 'apply' ? 'Apply this version' : 'Roll back to this version' ?></button>
                </form>
                <?php endif ?>
            </div>
        </details>
        <?php endforeach ?>
    </div>
    <?php endforeach ?>

    <?php if (!empty($st['history'])): ?>
    <h2 class="up-sec-title">History</h2>
    <div class="up-card">
        <?php foreach ($st['history'] as $h): ?>
        <div class="up-row">
            <span class="up-row-text"><?= e($bySha[$h['sha']]['subject'] ?? substr($h['sha'], 0, 7)) ?>
                <span class="up-row-sub"><?= e($fmt((string)$h['at'])) ?> · <?= ($h['kind'] ?? '') === 'rollback' ? 'rollback' : 'update' ?> · <?= e($h['by'] ?? '') ?></span></span>
            <span class="chip chip-sm <?= $h['ok'] ? 'chip-green' : 'chip-red' ?>"><?= $h['ok'] ? 'OK' : 'Error' ?></span>
        </div>
        <?php endforeach ?>
    </div>
    <?php endif ?>
<?php endif ?>

<?php page_foot(); ?>
