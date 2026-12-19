<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/sync_service.php';

secure_start();
// Plain 404 for anyone without permission, visitors included (a redirect to the sign-in page would reveal that the page exists)
require_can('logs', 'view');

$dav = new WebDavClient();
$davTestResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['test_webdav'])) {
    csrf_check();
    $davTestResult = $dav->testConnection();
}

$logsDir = get_logs_dir();
$generalLogPath = $logsDir . 'GeneralLog.txt';
$generalLogContent = file_exists($generalLogPath) ? file_get_contents($generalLogPath) : t('No log entries yet.');

// Scan the folders
$photosDir = $logsDir . 'gorseller/';
$reportsDir  = $logsDir . 'raporlar/';

$photoFolders = is_dir($photosDir) ? array_diff(scandir($photosDir) ?: [], ['.', '..']) : [];
$reportFolders  = is_dir($reportsDir) ? array_diff(scandir($reportsDir) ?: [], ['.', '..']) : [];

page_head('System Log & WebDAV', 'activity');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">System Log File</h1>
        <div class="page-subtitle">GeneralLog.txt and local file archive</div>
    </div>
    <div style="display: flex; gap: 8px;">
        <form method="post" style="display: inline;">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="test_webdav" value="1">
            <button type="submit" class="btn btn-secondary">
                🌐 WebDAV Test
            </button>
        </form>
        <a class="btn btn-primary" href="reports.php">
            ← Back to Reports
        </a>
    </div>
</div>

<?php if ($davTestResult !== null): ?>
    <div class="alert <?= $davTestResult['success'] ? 'alert-success' : 'alert-error' ?>" style="margin-bottom: 20px;">
        <span><?= $davTestResult['success'] ? '✓' : '⚠️' ?></span>
        <span><strong>WebDAV test result:</strong> <?= e($davTestResult['message']) ?></span>
    </div>
<?php endif ?>

<!-- WebDAV and archive status cards -->
<div class="form-row-3 form-row" style="margin-bottom: 20px;">
    <div class="card" style="margin-bottom: 0;">
        <div style="font-size: 13px; color: var(--text-secondary); margin-bottom: 4px;">WebDAV Integration</div>
        <div style="font-size: 16px; font-weight: 600;">
            <?php if ($dav->isEnabled()): ?>
                <span class="chip chip-green">Active (Connected)</span>
            <?php else: ?>
                <span class="chip chip-yellow">Inactive (Local Archiving)</span>
            <?php endif ?>
        </div>
        <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 6px;">
            Setting: <code>_private/config.php</code>
        </div>
    </div>

    <div class="card" style="margin-bottom: 0;">
        <div style="font-size: 13px; color: var(--text-secondary); margin-bottom: 4px;">Archived Image Folders</div>
        <div style="font-size: 20px; font-weight: 700; color: var(--primary);">
            <?= count($photoFolders) ?> <span style="font-size: 13px; font-weight: normal; color: var(--text-secondary);">Folders (/logs/gorseller/)</span>
        </div>
        <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 4px;">
            tagged kayit_ID_date
        </div>
    </div>

    <div class="card" style="margin-bottom: 0;">
        <div style="font-size: 13px; color: var(--text-secondary); margin-bottom: 4px;">Archived Excel Reports</div>
        <div style="font-size: 20px; font-weight: 700; color: var(--success);">
            <?= count($reportFolders) ?> <span style="font-size: 13px; font-weight: normal; color: var(--text-secondary);">Folders (/logs/raporlar/)</span>
        </div>
        <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 4px;">
            packages with the encrypted Excel file + log.txt
        </div>
    </div>
</div>

<!-- ── GeneralLog.txt viewer ── -->
<div class="card">
    <div class="card-header-flex">
        <h3 class="card-title-lg">📄 GeneralLog.txt (Main Log File)</h3>
        <span style="font-size: 12px; color: var(--text-tertiary);">
            Location: <code>_private/storage/logs/GeneralLog.txt</code>
        </span>
    </div>

    <pre style="background: var(--surface-variant); padding: 16px; border-radius: var(--radius); font-family: 'Consolas', monospace; font-size: 12px; line-height: 1.6; max-height: 480px; overflow-y: auto; white-space: pre-wrap; border: 1px solid var(--border); color: var(--text-primary);"><?= e($generalLogContent) ?></pre>
</div>

<!-- ── Archived folders ── -->
<div class="form-row-2 form-row">
    <div class="card">
        <h3 class="card-title-lg" style="margin-bottom: 12px;">📁 /logs/gorseller/ Folders</h3>
        <?php if (empty($photoFolders)): ?>
            <p style="font-size: 13px; color: var(--text-secondary);">No image folders uploaded yet.</p>
        <?php else: ?>
            <ul style="font-size: 13px; padding-left: 18px; line-height: 1.8;">
                <?php foreach ($photoFolders as $gf): ?>
                    <li><code><?= e($gf) ?></code></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </div>

    <div class="card">
        <h3 class="card-title-lg" style="margin-bottom: 12px;">📁 /logs/raporlar/ Folders</h3>
        <?php if (empty($reportFolders)): ?>
            <p style="font-size: 13px; color: var(--text-secondary);">No report folders generated yet.</p>
        <?php else: ?>
            <ul style="font-size: 13px; padding-left: 18px; line-height: 1.8;">
                <?php foreach ($reportFolders as $rf): ?>
                    <li><code><?= e($rf) ?></code> (report_encrypted, log.txt)</li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </div>
</div>

<?php page_foot(); ?>
