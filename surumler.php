<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/backup.php';

secure_start();
// Gizli sayfa: yalnız sahip görür; diğerlerine sade 404
if (!is_room_owner()) not_found();

$reqFile = __DIR__ . '/_private/storage/surum_istek.json';
if (versions_install_updater()) audit('updater_install', 'versions', []);
$st = versions_state();
$commits = $st['commits'] ?? [];
$current = (string)($st['current'] ?? '');
$bySha = array_column($commits, null, 'sha');
$success = '';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $sha = (string)($_POST['sha'] ?? '');
    if ($action === 'backup_now') {
        audit('backup_request', 'versions', []);
        if (backup_kick()) $success = 'Yedek alınıyor. Birkaç dakika sonra bu sayfada sonucu görürsünüz.';
        else $errors[] = 'Yedek başlatılamadı: sunucu arka planda görev çalıştırmaya izin vermiyor. Gece 03:00 yedeği yine alınır.';
    } elseif ($action === 'cancel') {
        @unlink($reqFile);
        audit('version_request_cancel', 'versions', []);
        $success = 'Bekleyen istek iptal edildi.';
    } elseif ($action === 'apply' && versions_busy() !== '') {
        $errors[] = 'Şu an süren ya da sırada bekleyen bir yükleme var. Bitince tekrar deneyin.';
    } elseif ($action === 'apply' && isset($bySha[$sha]) && $sha !== $current
              && ($current === '' || array_search($sha, array_keys($bySha), true) < array_search($current, array_keys($bySha), true))
              && $sha !== ($commits[0]['sha'] ?? '')) {
        // Uygulanmamış eski sürüm: en yenisi hepsini içerir, yalnız o onaylanır (onay sırasında yeni sürüm gelirse de buraya düşer)
        $errors[] = 'Bu sürümün yerine daha yeni bir sürüm geldi. Sayfadaki en yeni sürümü onaylayın; öncekilerin hepsini içerir.';
    } elseif ($action === 'apply' && isset($bySha[$sha]) && $sha !== $current) {
        $kind = $current !== '' && array_search($sha, array_keys($bySha), true) > array_search($current, array_keys($bySha), true) ? 'rollback' : 'apply';
        // 'x' kipi dosya varsa açmaz: iki sekmeden aynı anda gelen onaylar üst üste binmez
        $fh = @fopen($reqFile, 'x');
        if (!$fh) {
            $errors[] = 'Şu an süren ya da sırada bekleyen bir yükleme var. Bitince tekrar deneyin.';
        } else {
        fwrite($fh, json_encode(['sha' => $sha, 'kind' => $kind, 'by' => $_SESSION['username'] ?? '', 'at' => date('c')]));
        fclose($fh);
        audit('version_request', 'versions', ['sha' => substr($sha, 0, 12), 'kind' => $kind]);
        $success = ($kind === 'rollback' ? 'Geri dönüş' : 'Güncelleme') . (versions_kick()
            ? ' onaylandı. Sunucu önce yedek alıp şimdi uyguluyor.' : ' onaylandı. Sunucu önce yedek alıp en geç 5 dakika içinde uygulayacak.');
        }
    } else {
        $errors[] = 'Bu sürüm bulunamadı.';
    }
}
$pending = is_file($reqFile) ? (json_decode((string)file_get_contents($reqFile), true) ?: null) : null;
$busy = versions_busy();
$prog = versions_progress();
$steps = ['check' => 'Sürüm denetleniyor', 'backup_files' => 'Yedek alınıyor: dosyalar', 'backup_db' => 'Yedek alınıyor: veritabanı',
          'extract' => 'Dosyalar uygulanıyor', 'migrate' => 'Veritabanı güncelleniyor'];
// Son iş 30 dakikadan eskiyse ilerleme kartı gösterilmez (sonucu Geçmiş'te)
$showProg = $busy === 'running' || ($busy === '' && $prog && time() - (int)strtotime((string)($prog['step_at'] ?? '')) < 1800);
$fmt = fn(string $iso) => $iso ? date('d.m.Y H:i', strtotime($iso)) : '—';
$curIdx = $current === '' ? count($commits) : (array_search($current, array_keys($bySha), true) ?: 0);
$statusTr = ['A' => 'eklendi', 'M' => 'değişti', 'D' => 'silindi', 'R' => 'taşındı'];

page_head('Sürümler', 'permissions');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Sürümler</h1>
        <div class="page-subtitle">Bu sayfayı yalnız siz görürsünüz. Yeni bir sürüm siz onaylamadan siteye uygulanmaz; her uygulamadan önce dosya ve veritabanı yedeği alınır.</div>
    </div>
</div>

<?php if ($success): ?><div class="alert alert-success"><?= e(t($success)) ?></div><?php endif ?>
<?php foreach ($errors as $err): ?><div class="alert alert-error"><?= e(t($err)) ?></div><?php endforeach ?>

<?php $bk = backup_status(); $bkRun = !empty($bk['running_since']) && time() - (int)strtotime((string)$bk['running_since']) < 1800; $davOn = (new WebDavClient())->isEnabled(); ?>
<h2 class="up-sec-title">Gece yedeği</h2>
<div class="up-card">
    <div class="up-row">
        <span class="up-row-text"><?php if ($bkRun): ?>Şu an yedek alınıyor…<?php elseif (empty($bk['at'])): ?>Henüz yedek alınmadı. Her gece 03:00'te alınır.<?php else: ?>Son yedek: <?= e($fmt((string)$bk['at'])) ?><?php endif ?>
            <?php if (!$bkRun && !empty($bk['at'])): ?><span class="up-row-sub"><?= e((string)($bk['folder'] ?? '')) ?> · <?= e((string)($bk['msg'] ?? '')) ?></span><?php endif ?>
            <?php if (!$davOn): ?><span class="up-row-sub">WebDAV kapalı: yedek alınamaz. WebDAV ayarlarından açın.</span><?php endif ?></span>
        <?php if (!$bkRun && !empty($bk['at'])): ?><span class="chip chip-sm <?= !empty($bk['ok']) ? 'chip-green' : 'chip-red' ?>"><?= !empty($bk['ok']) ? 'Tamam' : 'Hata' ?></span><?php endif ?>
    </div>
    <?php if (!$bkRun && $davOn): ?>
    <form method="post" class="up-row">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="backup_now">
        <span class="up-row-text"><span class="up-row-sub">Veritabanı (tam + paylaşılabilir) ve site dosyaları WebDAV'daki yedekler klasörüne gider. Yedekler silinmez.</span></span>
        <button type="submit" class="btn btn-secondary btn-sm">Şimdi yedekle</button>
    </form>
    <?php endif ?>
    <?php if ($davOn): ?><a class="up-row" href="yedekler.php"><span class="up-row-text">Geçmiş yedekler<span class="up-row-sub">Yıl, ay ve gün klasörleri; dosyaları görüp indirebilirsiniz.</span></span><span class="ul-chev" aria-hidden="true">›</span></a><?php endif ?>
</div>
<?php if ($bkRun): ?><script>setTimeout(function () { location.href = 'surumler.php'; }, 15000);</script><?php endif ?>

<?php if (!$st): ?>
    <div class="up-card"><div class="up-row"><span class="up-row-text">Sunucudaki güncelleme görevi henüz çalışmadı. Birkaç dakika sonra tekrar bakın.</span></div></div>
<?php else: ?>
    <?php if (!empty($st['error'])): ?><div class="alert alert-error">Depoya ulaşılamadı. Son kontrol: <?= e($fmt((string)$st['checked_at'])) ?></div><?php endif ?>

    <?php if ($showProg): $cur = array_search($prog['step'] ?? '', array_keys($steps), true); $fin = !empty($prog['done']); $dav = (string)($prog['webdav'] ?? 'off'); ?>
    <h2 class="up-sec-title"><?= $busy === 'running' ? 'Yükleme sürüyor' : 'Son yükleme' ?></h2>
    <div class="up-card">
        <?php $vrCls = ['✓' => ' is-done', '⏳' => ' is-now', '✗' => ' is-fail', '⚠' => ' is-fail', '○' => ' is-later']; ?>
        <?php $i = 0; foreach ($steps as $label): $icon = ($fin && !empty($prog['ok'])) || ($cur !== false && $i < $cur) ? '✓'
            : ($cur === $i ? ($busy === 'running' ? '⏳' : '✗') : '○'); ?>
        <div class="up-row vr-step<?= $vrCls[$icon] ?>"><span class="vr-step-icon" aria-hidden="true"><?= $icon ?></span><span class="up-row-text"><?= $label ?></span></div>
        <?php $i++; endforeach ?>
        <?php if ($dav !== 'off'): ?>
        <?php $icon = ['running' => $busy === 'running' ? '⏳' : '✗', 'ok' => '✓'][$dav] ?? '⚠'; ?>
        <div class="up-row vr-step<?= $vrCls[$icon] ?>"><span class="vr-step-icon" aria-hidden="true"><?= $icon ?></span><span class="up-row-text"><?= $dav === 'error' ? 'Yedek WebDAV\'a kopyalanamadı. Sunucudaki yedek duruyor.' : 'Yedek WebDAV\'a kopyalanıyor' ?></span></div>
        <?php endif ?>
        <div class="up-row vr-step vr-result<?= $busy === 'running' ? ' is-now' : ($fin && !empty($prog['ok']) ? ' is-done' : ' is-fail') ?>"><span class="up-row-text"><b><?= $busy === 'running' ? 'Bitene kadar başka sürüm onaylanamaz. Sayfa kendini yeniler.'
            : ($fin && !empty($prog['ok']) ? 'Tamamlandı.' : ($fin ? 'Yükleme yapılamadı. Ayrıntı Geçmiş bölümünde.' : 'Yükleme yarıda kesilmiş görünüyor. Geçmiş bölümüne ve yedeklere bakın.')) ?></b></span></div>
    </div>
    <?php endif ?>
    <?php if ($busy !== ''): ?><script>setTimeout(function () { location.href = 'surumler.php'; }, 10000);</script><?php endif ?>

    <?php if ($pending): ?>
    <form method="post" class="up-card up-danger">
        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="cancel">
        <span class="up-row-text">Onay verildi, uygulanmayı bekliyor: <?= e($bySha[$pending['sha'] ?? '']['subject'] ?? substr((string)($pending['sha'] ?? ''), 0, 7)) ?>
            <span class="up-row-sub">Sunucu en geç 5 dakika içinde önce yedek alıp uygulayacak.</span></span>
        <button type="submit" class="btn btn-secondary btn-sm">İptal et</button>
    </form>
    <?php endif ?>

    <p class="up-note">Son kontrol: <?= e($fmt((string)($st['checked_at'] ?? ''))) ?> · Şu anki sürüm: <?= $current ? e(substr($current, 0, 7)) : 'henüz depodan uygulanmadı' ?></p>

    <?php foreach ([['Yeni sürümler', array_slice($commits, 0, $curIdx), 'apply'], ['Önceki sürümler', array_slice($commits, $curIdx), 'rollback']] as [$title, $list, $mode]): if (!$list) continue; ?>
    <h2 class="up-sec-title"><?= $title ?></h2>
    <div class="ul-list">
        <?php foreach ($list as $i => $c): $isCur = $c['sha'] === $current;
            $replaced = $mode === 'apply' && $i > 0; // en yeni sürüm hepsini içerir
            // Geri dönüşte geri alınacak sürümler: şu anki ile hedef arası
            $undo = $mode === 'rollback' ? array_map(fn($x) => '• ' . $x['subject'], array_slice($commits, $curIdx === count($commits) ? 0 : $curIdx, $i)) : [];
            $confirm = $mode === 'apply'
                ? t("Bu sürüm uygulansın mı?\n\n%s\n\n%s dosya değişecek. Önce yedek alınacak.", $c['subject'], count($c['files']))
                : t("Bu sürüme geri dönülsün mü?\n\nGeri alınacaklar:\n%s\n\nVeritabanı değişiklikleri geri alınmaz. Önce yedek alınacak.", implode("\n", $undo)); ?>
        <details class="vr-item<?= $replaced ? ' is-replaced' : '' ?>">
            <summary class="ul-row">
                <span class="ul-main">
                    <span class="ul-name"><?= e($c['subject']) ?></span>
                    <span class="ul-meta"><?= e($fmt($c['date'])) ?> · <?= e(substr($c['sha'], 0, 7)) ?><?= $isCur ? ' · <b>şu an sitede</b>' : '' ?><?= $replaced ? ' · ' . e(t('Daha yeni bir sürümle değiştirildi')) : '' ?></span>
                </span>
                <span class="ul-chev" aria-hidden="true">›</span>
            </summary>
            <div class="vr-body">
                <?php if ($c['body'] !== ''): ?><div class="vr-notes"><?= nl2br(e($c['body'])) ?></div><?php endif ?>
                <ul class="vr-files">
                    <?php foreach ($c['files'] as $f): [$k, $path] = array_pad(preg_split('/\s+/', $f, 2), 2, ''); ?>
                        <li><span class="z-meta"><?= e(t($statusTr[$k[0]] ?? $k)) ?></span> <?= e($path) ?></li>
                    <?php endforeach ?>
                </ul>
                <?php if (!$isCur && !$replaced && $busy === ''): ?>
                <form method="post" onsubmit="return confirm(this.dataset.msg);" data-msg="<?= e($confirm) ?>">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="apply">
                    <input type="hidden" name="sha" value="<?= e($c['sha']) ?>">
                    <button type="submit" class="btn <?= $mode === 'apply' ? 'btn-primary' : 'btn-secondary' ?> btn-sm"><?= $mode === 'apply' ? 'Bu sürümü uygula' : 'Bu sürüme geri dön' ?></button>
                </form>
                <?php endif ?>
            </div>
        </details>
        <?php endforeach ?>
    </div>
    <?php endforeach ?>

    <?php if (!empty($st['history'])): ?>
    <h2 class="up-sec-title">Geçmiş</h2>
    <div class="up-card">
        <?php foreach ($st['history'] as $h): ?>
        <div class="up-row">
            <span class="up-row-text"><?= e($bySha[$h['sha']]['subject'] ?? substr($h['sha'], 0, 7)) ?>
                <span class="up-row-sub"><?= e($fmt((string)$h['at'])) ?> · <?= ($h['kind'] ?? '') === 'rollback' ? 'geri dönüş' : 'uygulama' ?> · <?= e($h['by'] ?? '') ?></span></span>
            <span class="chip chip-sm <?= $h['ok'] ? 'chip-green' : 'chip-red' ?>"><?= $h['ok'] ? 'Tamam' : 'Hata' ?></span>
        </div>
        <?php endforeach ?>
    </div>
    <?php endif ?>
<?php endif ?>

<?php page_foot(); ?>
