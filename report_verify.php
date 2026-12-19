<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/report_verify.php';

secure_start();
require_login();
require_view('reports');

$error = '';
$result = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $error = 'The file is too large to be a report of this panel.'; // over post_max_size PHP drops the whole request, the CSRF token included
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $f = $_FILES['report'] ?? null;
    if (!$f || is_array($f['name']) || (int)$f['error'] === UPLOAD_ERR_NO_FILE) {
        $error = 'Please select a report file.';
    } elseif (in_array((int)$f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || (int)$f['size'] > REPORT_VERIFY_MAX_BYTES) {
        $error = 'The file is too large to be a report of this panel.';
    } elseif ((int)$f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name']) || (int)$f['size'] === 0) {
        $error = 'The file could not be uploaded or is empty.';
    } else {
        // Same scope as the list on reports.php
        $all = ($_SESSION['role'] ?? '') === 'admin' || can('reports', 'edit');
        $st = db()->prepare("SELECT r.id, r.status, r.date_from, r.date_to, r.file_name, r.file_password, r.room_id, rm.name AS room_name
            FROM reports r LEFT JOIN rooms rm ON rm.id = r.room_id WHERE r.status = 'ready'" . ($all ? '' : ' AND r.requested_by = ?') . ' ORDER BY r.id DESC');
        $st->execute($all ? [] : [(int)$_SESSION['uid']]);
        // The upload stays in PHP's temp folder and is gone when the request ends
        $result = verify_report_file((string)file_get_contents($f['tmp_name']), $st->fetchAll(), __DIR__ . '/_private/storage/reports/');
    }
}

page_head('Verify Report', 'reports');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Verify Report</h1>
        <div class="page-subtitle">Check whether a report file was changed after this panel created it</div>
    </div>
    <a class="btn btn-secondary" href="reports.php">← Back to Reports</a>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-error" role="alert"><?= e(t($error)) ?></div>
<?php elseif ($result):
    $rep = $result['report'];
    $cells = $result['cells'];
?>
    <div class="alert <?= in_array($result['state'], ['identical', 'same'], true) ? 'alert-success' : 'alert-error' ?>" role="alert" style="display: block;">
        <?php if ($result['state'] === 'identical'): ?>
            <p><strong>✓ This is the original file.</strong></p>
            <p>It is exactly the same as the report on the server; nothing was changed.</p>
        <?php elseif ($result['state'] === 'same'): ?>
            <p><strong>✓ The contents were not changed.</strong></p>
            <p>The file was saved again, but every cell is the same as in the original report. Looks such as colours and widths are not compared.</p>
        <?php elseif ($result['state'] === 'changed'): ?>
            <p><strong>✕ The contents were changed.</strong></p>
            <?php if ($cells): ?>
                <p><?= e(t('Number of cells that differ from the original: %s', (string)count($cells))) ?></p>
                <p><?= e(t('Cells: %s', implode(', ', array_slice($cells, 0, 20)) . (count($cells) > 20 ? ' …' : ''))) ?></p>
            <?php endif ?>
            <?php if ($result['sheets'] > 0): ?><p>A sheet that is not in the original was added.</p><?php endif ?>
        <?php else: ?>
            <p><strong>This file could not be verified.</strong></p>
            <p>It matches no report. It may not come from this panel, its password may have been changed, or it may be an older report that was saved again.</p>
        <?php endif ?>
        <?php if ($result['hidden']): ?><p>Careful: this file has hidden rows or columns.</p><?php endif ?>
        <?php if ($rep): ?>
            <p><?= e(t('Report #%s', (string)$rep['id'])) ?> · <?= !empty($rep['room_name']) ? e($rep['room_name']) : '<em>All Halls</em>' ?> · <?= date('d.m.Y', strtotime($rep['date_from'])) ?> — <?= date('d.m.Y', strtotime($rep['date_to'])) ?></p>
        <?php endif ?>
    </div>
<?php endif ?>

<form class="card" method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="form-group">
        <label class="form-label" for="verifyFile">Report file (.xlsx or .zip)</label>
        <input class="form-control" type="file" id="verifyFile" name="report" accept=".xlsx,.zip" required>
    </div>
    <p style="font-size: 13px; color: var(--text-secondary); margin-bottom: 12px;">The password is not needed. The file you send is only compared and is not kept.</p>
    <button class="btn btn-primary" type="submit">Verify</button>
</form>

<?php page_foot(); ?>
