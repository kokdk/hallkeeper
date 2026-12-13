<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/sync_service.php';

secure_start();
// Ziyaretçi dahil yetkisi olmayana sade 404 (giriş sayfasına yönlendirmek sayfanın varlığını belli ederdi)
require_can('logs', 'view');

$dav = new WebDavClient();
$davTestResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['test_webdav'])) {
    csrf_check();
    $davTestResult = $dav->testConnection();
}

$logsDir = get_logs_dir();
$generalLogPath = $logsDir . 'GeneralLog.txt';
$generalLogContent = file_exists($generalLogPath) ? file_get_contents($generalLogPath) : t('Henüz kütük kaydı oluşmadı.');

// Klasörleri tara
$gorsellerDir = $logsDir . 'gorseller/';
$raporlarDir  = $logsDir . 'raporlar/';

$gorselFolders = is_dir($gorsellerDir) ? array_diff(scandir($gorsellerDir) ?: [], ['.', '..']) : [];
$raporFolders  = is_dir($raporlarDir) ? array_diff(scandir($raporlarDir) ?: [], ['.', '..']) : [];

page_head('Sistem Kütüğü & WebDAV', 'activity');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Sistem Kütük Dosyası</h1>
        <div class="page-subtitle">GeneralLog.txt ve yerel dosya arşivi</div>
    </div>
    <div style="display: flex; gap: 8px;">
        <form method="post" style="display: inline;">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="test_webdav" value="1">
            <button type="submit" class="btn btn-secondary">
                🌐 WebDAV Testi
            </button>
        </form>
        <a class="btn btn-primary" href="reports.php">
            ← Raporlara Dön
        </a>
    </div>
</div>

<?php if ($davTestResult !== null): ?>
    <div class="alert <?= $davTestResult['success'] ? 'alert-success' : 'alert-error' ?>" style="margin-bottom: 20px;">
        <span><?= $davTestResult['success'] ? '✓' : '⚠️' ?></span>
        <span><strong>WebDAV Test Sonucu:</strong> <?= e($davTestResult['message']) ?></span>
    </div>
<?php endif ?>

<!-- WebDAV ve Arşiv Durum Kartları -->
<div class="form-row-3 form-row" style="margin-bottom: 20px;">
    <div class="card" style="margin-bottom: 0;">
        <div style="font-size: 13px; color: var(--text-secondary); margin-bottom: 4px;">WebDAV Entegrasyonu</div>
        <div style="font-size: 16px; font-weight: 600;">
            <?php if ($dav->isEnabled()): ?>
                <span class="chip chip-green">Aktif (Bağlı)</span>
            <?php else: ?>
                <span class="chip chip-yellow">Pasif (Yerel Arşivleme)</span>
            <?php endif ?>
        </div>
        <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 6px;">
            Ayar: <code>_private/config.php</code>
        </div>
    </div>

    <div class="card" style="margin-bottom: 0;">
        <div style="font-size: 13px; color: var(--text-secondary); margin-bottom: 4px;">Arşivlenmiş Görsel Klasörleri</div>
        <div style="font-size: 20px; font-weight: 700; color: var(--primary);">
            <?= count($gorselFolders) ?> <span style="font-size: 13px; font-weight: normal; color: var(--text-secondary);">Klasör (/logs/gorseller/)</span>
        </div>
        <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 4px;">
            kayit_ID_tarih etiketli
        </div>
    </div>

    <div class="card" style="margin-bottom: 0;">
        <div style="font-size: 13px; color: var(--text-secondary); margin-bottom: 4px;">Arşivlenmiş Excel Raporları</div>
        <div style="font-size: 20px; font-weight: 700; color: var(--success);">
            <?= count($raporFolders) ?> <span style="font-size: 13px; font-weight: normal; color: var(--text-secondary);">Klasör (/logs/raporlar/)</span>
        </div>
        <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 4px;">
            excel + zip + log.txt içeren paketler
        </div>
    </div>
</div>

<!-- ── GeneralLog.txt İçerik Görüntüleyici ── -->
<div class="card">
    <div class="card-header-flex">
        <h3 class="card-title-lg">📄 GeneralLog.txt (Ana Kütük Dosyası)</h3>
        <span style="font-size: 12px; color: var(--text-tertiary);">
            Konum: <code>_private/storage/logs/GeneralLog.txt</code>
        </span>
    </div>

    <pre style="background: var(--surface-variant); padding: 16px; border-radius: var(--radius); font-family: 'Consolas', monospace; font-size: 12px; line-height: 1.6; max-height: 480px; overflow-y: auto; white-space: pre-wrap; border: 1px solid var(--border); color: var(--text-primary);"><?= e($generalLogContent) ?></pre>
</div>

<!-- ── Arşivlenmiş Klasörler Listesi ── -->
<div class="form-row-2 form-row">
    <div class="card">
        <h3 class="card-title-lg" style="margin-bottom: 12px;">📁 /logs/gorseller/ Klasörleri</h3>
        <?php if (empty($gorselFolders)): ?>
            <p style="font-size: 13px; color: var(--text-secondary);">Henüz yüklenmiş görsel klasörü yok.</p>
        <?php else: ?>
            <ul style="font-size: 13px; padding-left: 18px; line-height: 1.8;">
                <?php foreach ($gorselFolders as $gf): ?>
                    <li><code><?= e($gf) ?></code></li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </div>

    <div class="card">
        <h3 class="card-title-lg" style="margin-bottom: 12px;">📁 /logs/raporlar/ Klasörleri</h3>
        <?php if (empty($raporFolders)): ?>
            <p style="font-size: 13px; color: var(--text-secondary);">Henüz üretilmiş rapor klasörü yok.</p>
        <?php else: ?>
            <ul style="font-size: 13px; padding-left: 18px; line-height: 1.8;">
                <?php foreach ($raporFolders as $rf): ?>
                    <li><code><?= e($rf) ?></code> (rapor_sifreli.zip, log.txt)</li>
                <?php endforeach ?>
            </ul>
        <?php endif ?>
    </div>
</div>

<?php page_foot(); ?>
