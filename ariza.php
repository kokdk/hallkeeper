<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/sync_service.php';

secure_start();
require_view('incidents');

$st = db()->prepare("SELECT i.*, r.name AS room_name, u.username AS reporter_name, res.username AS resolver_name FROM incidents i LEFT JOIN rooms r ON r.id = i.room_id LEFT JOIN users u ON u.id = i.reported_by LEFT JOIN users res ON res.id = i.resolved_by WHERE i.id = ?");
$st->execute([(int)($_GET['id'] ?? 0)]);
$inc = $st->fetch() ?: not_found();

$in = isset($_SESSION['uid']);
$incId = (int)$inc['id'];
$isResolved = ($inc['status'] === 'resolved');
$success = (string)($_SESSION['inc_flash'] ?? '');   // incidents.php'deki işlemin sonucu
unset($_SESSION['inc_flash']);

[$statusClass, $statusText] = [
    'open' => ['chip-red', 'Açık'],
    'in_progress' => ['chip-yellow', '⏳ İnceleniyor'],
    'resolved' => ['chip-green', '✓ Çözüldü'],
][$inc['status']] ?? ['chip-grey', $inc['status']];
[$sevClass, $sevText] = [
    'critical' => ['chip-red', '🚨 Acil / Kritik'],
    'high' => ['chip-red', '🔴 Yüksek öncelik'],
    'medium' => ['chip-yellow', '🟡 Orta öncelik'],
    'low' => ['chip-green', '🟢 Düşük öncelik'],
][$inc['severity']] ?? ['chip-grey', $inc['severity']];
$occured = [
    'today' => 'Bildirildiği gün',
    'this_week' => 'Bildirildiği hafta içinde',
    'last_week' => 'Bildirilmeden önceki hafta',
][$inc['time_occured_type']] ?? '';
if ($inc['time_occured_type'] === 'custom' && !empty($inc['custom_date'])) $occured = date('d.m.Y', strtotime($inc['custom_date']));

$photos = $in ? get_entity_attachments('incident', $incId) : [];   // görseller yalnız girişli kullanıcıya
$canEdit = $in && can('incidents', 'edit');
$canDel = $in && can('incidents', 'del');

page_head(t('Arıza: %s', $inc['title']), 'incidents');
?>

<a class="inc-back" href="incidents.php">← Arızalar</a>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<div class="card inc-detail inc-<?= e($inc['status']) ?>">
    <div class="inc-detail-chips">
        <span class="chip <?= $statusClass ?>"><?= e(t($statusText)) ?></span>
        <span class="chip <?= $sevClass ?>"><?= e(t($sevText)) ?></span>
        <?php if (is_room_owner()): ?><span class="inc-no">#<?= $incId ?></span><?php endif ?>
    </div>

    <h1 class="inc-detail-title"><?= e($inc['title']) ?></h1>
    <div class="inc-detail-where">🏛️ <?= e($inc['room_name'] ?: t('Genel Alan / Bina')) ?><?= !empty($inc['location_desc']) ? ' · ' . e($inc['location_desc']) : '' ?></div>

    <dl class="inc-facts">
        <div><dt>Oluşma zamanı</dt><dd><?= e(t($occured)) ?></dd></div>
        <div><dt>Bildiren</dt><dd><?= e($inc['reporter_name'] ?? '—') ?> · <?= date('d.m.Y H:i', strtotime($inc['created_at'])) ?></dd></div>
        <?php if ($isResolved && !empty($inc['resolved_at'])): ?>
            <div><dt>Gideren</dt><dd><?= e($inc['resolver_name'] ?? '—') ?> · <?= date('d.m.Y H:i', strtotime($inc['resolved_at'])) ?></dd></div>
        <?php endif ?>
    </dl>

    <?php if (!empty($inc['description'])): ?>
        <p class="inc-detail-desc"><?= e($inc['description']) ?></p>
    <?php endif ?>

    <?php if ($isResolved && !empty($inc['resolution_note'])): ?>
        <div class="inc-detail-note"><strong>Çözüm notu:</strong> <?= e($inc['resolution_note']) ?></div>
    <?php endif ?>

    <?php if ($photos): ?>
        <div class="inc-photos">
            <?php foreach ($photos as $ph): ?>
                <a href="image_view.php?id=<?= (int)$ph['id'] ?>" target="_blank" title="Büyütmek için tıklayın">
                    <img src="image_view.php?id=<?= (int)$ph['id'] ?>" alt="<?= e($ph['file_name']) ?>" loading="lazy">
                </a>
            <?php endforeach ?>
        </div>
    <?php endif ?>
</div>

<?php if ($canEdit || $canDel): ?>
<div class="card inc-actions">
    <?php if ($canEdit && !$isResolved): ?>
        <form method="post" action="incidents.php" class="inc-resolve">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="resolve_incident">
            <input type="hidden" name="from" value="detail">
            <input type="hidden" name="incident_id" value="<?= $incId ?>">
            <label class="form-label" for="resolution_note">Yapılan işlem / çözüm notu</label>
            <textarea class="form-control" id="resolution_note" name="resolution_note" rows="2" placeholder="Örn: Yeni kapı kolu ve kilit takıldı, kontrol edildi."></textarea>
            <button type="submit" class="btn btn-success">✓ Çözüldü Olarak İşaretle</button>
        </form>
    <?php elseif ($canEdit): ?>
        <form method="post" action="incidents.php">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reopen_incident">
            <input type="hidden" name="from" value="detail">
            <input type="hidden" name="incident_id" value="<?= $incId ?>">
            <button type="submit" class="btn btn-secondary">Tekrar Aç</button>
        </form>
    <?php endif ?>
    <?php if ($canDel): ?>
        <form method="post" action="incidents.php" onsubmit="return confirm('Bu arıza kaydı Silinenler bölümüne taşınsın mı?');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete_incident">
            <input type="hidden" name="from" value="detail">
            <input type="hidden" name="incident_id" value="<?= $incId ?>">
            <button type="submit" class="btn btn-danger">Sil</button>
        </form>
    <?php endif ?>
</div>
<?php endif ?>

<?php page_foot(); ?>
