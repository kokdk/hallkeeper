<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/sync_service.php';

secure_start();
// Ziyaretçi dahil yetkisi olmayana sade 404 (giriş sayfasına yönlendirmek sayfanın varlığını belli ederdi)
require_can('webdav', 'view');

/** Kayıtlı test mesajını çevirir; bağlantı hatasının sonundaki teknik ayrıntı (curl/HTTP) olduğu gibi kalır. */
function webdav_msg(string $m): string {
    $p = 'Bağlantı Hatası: WebDAV sunucusuna ulaşılamadı.';
    return str_starts_with($m, $p) ? t($p) . substr($m, strlen($p)) : t($m);
}

$success = '';
$errors  = [];
$action  = $_POST['action'] ?? '';

// ── YARDIMCI BOYUT FORMATLAMA ──
function format_bytes(?int $bytes): string {
    if ($bytes === null) return '—';
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
    return round($bytes / 1048576, 2) . ' MB';
}

$syncReport = null;

// ── POST İŞLEMLERİ ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // 1. WebDAV Ayarlarını Kaydet / Güncelle
    if ($action === 'save_webdav_settings') {
        $url      = trim((string)($_POST['webdav_url'] ?? ''));
        $username = trim((string)($_POST['webdav_username'] ?? ''));
        $password = (string)($_POST['webdav_password'] ?? '');
        $rootDir  = trim((string)($_POST['webdav_root_dir'] ?? 'logs'));
        $enabled  = isset($_POST['webdav_enabled']) ? '1' : '0';

        if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) {
            $errors[] = 'Lütfen geçerli bir WebDAV bağlantı URL adresi giriniz (örn: https://dav.ornek.com/webdav/).';
        }

        if (empty($errors)) {
            set_setting('webdav_enabled', $enabled);
            set_setting('webdav_url', $url);
            set_setting('webdav_username', $username);
            set_setting('webdav_root_dir', $rootDir ?: 'logs');

            // Şifre girilmişse AES-256 ile şifreleyip kaydet
            if ($password !== '') {
                $encryptedPass = encrypt_secret($password);
                set_setting('webdav_password', $encryptedPass);
            }

            audit('webdav_settings_update', 'settings', [
                'url'      => $url,
                'username' => $username,
                'enabled'  => $enabled === '1'
            ]);
            append_general_log('WEBDAV_AYAR', $_SESSION['username'] ?? 'admin', "WebDAV Ayarları Güncellendi", ['url' => $url]);

            $success = 'WebDAV bağlantı ayarları başarıyla kaydedildi. Şifreniz sunucuda AES-256 algoritmasıyla şifrelenerek güvene alındı.';

            // Kaydettikten sonra otomatik test et
            $dav = new WebDavClient();
            $dav->testConnection();
        }
    }

    // 2. Canlı Bağlantı Testi
    if ($action === 'test_connection') {
        $dav = new WebDavClient();
        $testRes = $dav->testConnection();
        if ($testRes['success']) {
            $success = $testRes['message'];
        } else {
            $errors[] = webdav_msg($testRes['message']);
        }
    }

    // 3. Manuel Senkronizasyon (Tüm Dosyaları WebDAV'a Aktar ve Doğrula)
    if ($action === 'manual_sync') {
        $dav = new WebDavClient();
        if (!$dav->isEnabled()) {
            $errors[] = 'WebDAV entegrasyonu aktif değil. Lütfen önce ayarları kaydedip aktif hale getirin.';
        } else {
            $syncReport = perform_full_sync_and_verify(true);
            if ($syncReport['success']) {
                $success = "Manuel senkronizasyon ve dosya doğrulama tamamlandı! Toplam {$syncReport['total']} dosyanın tamamı WebDAV uzak sunucusuna yüklendi ve bayt boyutları tam eşleşmeyle doğrulandı.";
            } else {
                $errors[] = "Senkronizasyon tamamlandı ancak bazı dosyalarda doğrulama sorunu var ({$syncReport['verified']}/{$syncReport['total']} doğrulandı, {$syncReport['mismatch']} boyut farkı, {$syncReport['failed']} eksik). Aşağıdaki detaylı kontrol tablosundan durumu inceleyebilirsiniz.";
            }
            audit('webdav_manual_sync', 'webdav', ['total' => $syncReport['total'] ?? 0, 'verified' => $syncReport['verified'] ?? 0]);
            append_general_log('WEBDAV_MANUEL_SENK', $_SESSION['username'] ?? 'admin', "Manuel senkronizasyon ve doğrulama yapıldı ({$syncReport['verified']}/{$syncReport['total']} doğrulandı)");
        }
    }

    // 4. Sadece Doğrulama / Bütünlük Kontrolü (Dry-Check, Yükleme Yapmaz)
    if ($action === 'verify_only') {
        $dav = new WebDavClient();
        if (!$dav->isEnabled()) {
            $errors[] = 'WebDAV entegrasyonu aktif değil. Lütfen önce ayarları kaydedip aktif hale getirin.';
        } else {
            $syncReport = perform_full_sync_and_verify(false);
            if ($syncReport['success']) {
                $success = "WebDAV sunucu dosya bütünlük kontrolü tamamlandı! {$syncReport['total']} dosyanın tamamı uzak sunucuda mevcut ve boyutları yerel dosyalarla birebir eşleşiyor.";
            } else {
                $errors[] = "Dosya kontrolü tamamlandı: {$syncReport['verified']}/{$syncReport['total']} dosya doğrulandı ({$syncReport['mismatch']} boyut uyuşmazlığı, {$syncReport['failed']} sunucuda bulunamadı).";
            }
            append_general_log('WEBDAV_KONTROL', $_SESSION['username'] ?? 'admin', "Uzak sunucu dosya kontrolü yapıldı ({$syncReport['verified']}/{$syncReport['total']} doğrulandı)");
        }
    }
}

// ── Rapor hafızasını yükle ──
if ($syncReport === null) {
    $lastReportJson = get_setting('webdav_last_sync_report');
    if (!empty($lastReportJson)) {
        $syncReport = json_decode($lastReportJson, true);
    }
}

// ── Mevcut Ayarları Çek ──
$davClient = new WebDavClient();
$currentUrl      = get_setting('webdav_url', (string)(cfg()['webdav']['base_url'] ?? ''));
$currentUsername = get_setting('webdav_username', (string)(cfg()['webdav']['username'] ?? ''));
$currentRootDir  = get_setting('webdav_root_dir', (string)(cfg()['webdav']['root_dir'] ?? 'logs'));
$currentEnabled  = get_setting('webdav_enabled', (string)(cfg()['webdav']['enabled'] ? '1' : '0')) === '1';
$hasPassword     = (get_setting('webdav_password') !== null && get_setting('webdav_password') !== '') || !empty(cfg()['webdav']['password']);

$lastStatus  = get_setting('webdav_last_test_status', 'unknown');
$lastMessage = get_setting('webdav_last_test_message', 'Henüz bağlantı testi yapılmadı.');
$lastTestAt  = get_setting('webdav_last_test_at');

$logsDir = get_logs_dir();
$generalLogPath = $logsDir . 'GeneralLog.txt';
$generalLogContent = file_exists($generalLogPath) ? file_get_contents($generalLogPath) : t('Kütük kaydı henüz oluşmadı.');

page_head('WebDAV Durumu', 'webdav');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">WebDAV Entegrasyonu</h1>
        <div class="page-subtitle">Bulut dosya yedekleme ve senkronizasyon</div>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <form method="post" style="display: inline; margin: 0;">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="test_connection">
            <button type="submit" class="btn btn-secondary">
                ⚡ Test Et
            </button>
        </form>
        <button type="button" class="btn btn-primary" id="openSettingsModalBtn">
            ✏️ Ayarları Düzenle
        </button>
    </div>
</div>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<!-- ── CANLI DURUM GÖSTERGE KARTI ── -->
<div class="card" style="padding: 20px; margin-bottom: 20px;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 14px;">
        <div style="display: flex; align-items: center; gap: 14px;">
            <?php if (!$currentEnabled): ?>
                <div style="width: 14px; height: 14px; border-radius: 50%; background: #9aa0a6;"></div>
                <div>
                    <h2 style="font-size: 18px; font-weight: 600; color: var(--text-secondary); margin: 0;">
                        WebDAV Pasif (Devre Dışı)
                    </h2>
                    <p style="font-size: 13px; color: var(--text-tertiary); margin-top: 2px;">
                        Görseller ve raporlar yerel diskte arşivleniyor.
                    </p>
                </div>
            <?php elseif ($lastStatus === 'connected'): ?>
                <div style="width: 14px; height: 14px; border-radius: 50%; background: #188038; box-shadow: 0 0 10px rgba(24,128,56,0.8);"></div>
                <div>
                    <h2 style="font-size: 18px; font-weight: 600; color: var(--success); margin: 0;">
                        Bağlantı Aktif &amp; Sorunsuz
                    </h2>
                    <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">
                        Uzak sunucuyla iletişim açık. Dosyalar aktarılıyor.
                    </p>
                </div>
            <?php elseif ($lastStatus === 'auth_failed'): ?>
                <div style="width: 14px; height: 14px; border-radius: 50%; background: #ea8600;"></div>
                <div>
                    <h2 style="font-size: 18px; font-weight: 600; color: var(--warn); margin: 0;">
                        Yetkilendirme Hatası
                    </h2>
                    <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">
                        Kullanıcı adı veya şifre sunucu tarafından reddedildi.
                    </p>
                </div>
            <?php else: ?>
                <div style="width: 14px; height: 14px; border-radius: 50%; background: #d93025;"></div>
                <div>
                    <h2 style="font-size: 18px; font-weight: 600; color: var(--danger); margin: 0;">
                        Bağlantı Hatası
                    </h2>
                    <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">
                        WebDAV sunucu adresine ulaşılamadı.
                    </p>
                </div>
            <?php endif ?>
        </div>

        <div style="font-size: 12px; color: var(--text-tertiary);">
            <div>Son Test: <strong><?= $lastTestAt ? e($lastTestAt) : 'Henüz yapılmadı' ?></strong></div>
            <?php if ($lastMessage && $lastMessage !== 'Henüz bağlantı testi yapılmadı.'): ?>
                <div style="margin-top: 2px; max-width: 280px; font-style: italic;"><?= e(webdav_msg($lastMessage)) ?></div>
            <?php endif ?>
        </div>
    </div>
</div>

<!-- ── BİLGİ VE AKSİYON KARTLARI ── -->
<div class="form-row-2 form-row" style="margin-bottom: 20px;">
    <!-- Bilgi Kartı -->
    <div class="card">
        <div class="card-header-flex">
            <h3 class="card-title-lg">Bağlantı Detayları</h3>
            <span class="chip <?= $currentEnabled ? 'chip-green' : 'chip-grey' ?>">
                <?= $currentEnabled ? 'Aktif' : 'Pasif' ?>
            </span>
        </div>

        <div style="display: grid; gap: 12px; font-size: 14px;">
            <div>
                <div style="font-size: 12px; color: var(--text-secondary);">Sunucu Adresi (URL):</div>
                <div style="font-family: monospace; font-size: 13px; word-break: break-all; color: var(--primary); margin-top: 2px;">
                    <?= !empty($currentUrl) ? e($currentUrl) : '<em>Tanımlanmadı</em>' ?>
                </div>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <div style="font-size: 12px; color: var(--text-secondary);">Kullanıcı Adı:</div>
                    <div style="font-weight: 600; margin-top: 2px;">
                        <?= !empty($currentUsername) ? e($currentUsername) : '<em>Tanımlanmadı</em>' ?>
                    </div>
                </div>
                <div>
                    <div style="font-size: 12px; color: var(--text-secondary);">Kök Klasör:</div>
                    <div style="font-family: monospace; font-size: 13px; margin-top: 2px;">
                        /<?= e($currentRootDir) ?>/
                    </div>
                </div>
            </div>

            <div>
                <div style="font-size: 12px; color: var(--text-secondary);">Şifre:</div>
                <div style="display: flex; align-items: center; gap: 8px; margin-top: 2px;">
                    <span style="font-family: monospace; font-size: 15px; letter-spacing: 2px; color: var(--text-secondary);">
                        <?= $hasPassword ? '••••••••••••' : '<em>Tanımlanmadı</em>' ?>
                    </span>
                    <?php if ($hasPassword): ?>
                        <span class="chip chip-blue chip-sm">AES-256 Şifreli</span>
                    <?php endif ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Hızlı Aksiyon & Durum Özeti -->
    <div class="card" style="display: flex; flex-direction: column; justify-content: space-between;">
        <div>
            <h3 class="card-title-lg" style="margin-bottom: 8px;">Dosya Senkronizasyonu</h3>
            <p style="font-size: 13px; color: var(--text-secondary); line-height: 1.45; margin-bottom: 14px;">
                Yerel raporları ve fotoğrafları uzak WebDAV sunucusuna aktarın veya dosya bütünlüğünü doğrulayın.
            </p>

            <div style="display: flex; flex-direction: column; gap: 10px;">
                <form method="post" onsubmit="return confirm('Tüm yerel dosyalar WebDAV sunucusuna yüklenecek ve bayt boyutları doğrulanacaktır. Başlatılsın mı?');">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="manual_sync">
                    <button type="submit" class="btn btn-primary" style="width: 100%; justify-content: center; padding: 10px;">
                        🔄 Şimdi Senkronize Et &amp; Doğrula
                    </button>
                </form>

                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="verify_only">
                    <button type="submit" class="btn btn-secondary" style="width: 100%; justify-content: center; padding: 9px;">
                        🔍 Dosyaları Kontrol Et (Dry-Check)
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- ── DOSYA KONTROL & SENKRONİZASYON DOĞRULAMA RAPORU ── -->
<div class="card" style="margin-bottom: 24px;">
    <div class="card-header-flex">
        <div>
            <h3 class="card-title-lg">📊 Dosya Kontrol &amp; Bütünlük Doğrulama Raporu</h3>
            <div style="font-size: 12px; color: var(--text-secondary); margin-top: 2px;">
                Her bir dosyanın WebDAV uzak sunucusundaki mevcudiyeti, HTTP yanıt kodu ve bayt boyutu kontrol sonucu
            </div>
        </div>
        <?php if ($syncReport): ?>
            <div style="text-align: right;">
                <span class="chip <?= $syncReport['success'] ? 'chip-green' : 'chip-yellow' ?>">
                    <?= $syncReport['action'] === 'upload_and_verify' ? '🔄 Yükleme &amp; Doğrulama' : '🔍 Sadece Kontrol (Dry-Check)' ?>
                </span>
                <div style="font-size: 11px; color: var(--text-tertiary); margin-top: 4px;">
                    Rapor Tarihi: <?= e($syncReport['timestamp'] ?? '') ?>
                </div>
            </div>
        <?php endif ?>
    </div>

    <?php if ($syncReport): ?>
        <!-- Özet KPI Kartları -->
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 12px; margin-bottom: 18px;">
            <div style="background: var(--surface-variant); padding: 14px; border-radius: var(--radius); text-align: center;">
                <div style="font-size: 11px; font-weight: 600; color: var(--text-secondary); text-transform: uppercase;">Toplam Dosya</div>
                <div style="font-size: 24px; font-weight: 700; margin-top: 4px;"><?= (int)($syncReport['total'] ?? 0) ?></div>
            </div>
            <div style="background: rgba(24, 128, 56, 0.1); border: 1px solid rgba(24, 128, 56, 0.3); padding: 14px; border-radius: var(--radius); text-align: center;">
                <div style="font-size: 11px; font-weight: 600; color: #188038; text-transform: uppercase;">✓ Başarıyla Doğrulandı</div>
                <div style="font-size: 24px; font-weight: 700; color: #188038; margin-top: 4px;"><?= (int)($syncReport['verified'] ?? 0) ?></div>
            </div>
            <div style="background: rgba(234, 134, 0, 0.1); border: 1px solid rgba(234, 134, 0, 0.3); padding: 14px; border-radius: var(--radius); text-align: center;">
                <div style="font-size: 11px; font-weight: 600; color: #ea8600; text-transform: uppercase;">⚠️ Boyut Uyuşmazlığı</div>
                <div style="font-size: 24px; font-weight: 700; color: #ea8600; margin-top: 4px;"><?= (int)($syncReport['mismatch'] ?? 0) ?></div>
            </div>
            <div style="background: rgba(217, 48, 37, 0.1); border: 1px solid rgba(217, 48, 37, 0.3); padding: 14px; border-radius: var(--radius); text-align: center;">
                <div style="font-size: 11px; font-weight: 600; color: #d93025; text-transform: uppercase;">✕ Sunucuda Yok / Hata</div>
                <div style="font-size: 24px; font-weight: 700; color: #d93025; margin-top: 4px;"><?= (int)($syncReport['failed'] ?? 0) ?></div>
            </div>
        </div>

        <?php if (!empty($syncReport['items'])): ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Tür</th>
                            <th>Dosya Adı &amp; Uzak Konum</th>
                            <th>Yerel Boyut</th>
                            <th>WebDAV Boyutu</th>
                            <th>HTTP Kod</th>
                            <th>Doğrulama Durumu</th>
                            <th>Teşhis / Mesaj</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($syncReport['items'] as $item): ?>
                            <tr>
                                <td>
                                    <span class="chip chip-grey chip-sm"><?= e($item['type']) ?></span>
                                </td>
                                <td>
                                    <div style="font-weight: 600; font-size: 13px;"><?= e($item['file_name']) ?></div>
                                    <div style="font-size: 11px; color: var(--text-tertiary); font-family: monospace;">/<?= e($item['remote_path']) ?></div>
                                </td>
                                <td style="white-space: nowrap; font-family: monospace; font-size: 12px;">
                                    <?= format_bytes($item['local_size']) ?>
                                </td>
                                <td style="white-space: nowrap; font-family: monospace; font-size: 12px;">
                                    <?= format_bytes($item['remote_size']) ?>
                                </td>
                                <td>
                                    <?php if ($item['http_code'] > 0): ?>
                                        <code style="font-size: 11px;"><?= (int)$item['http_code'] ?></code>
                                    <?php else: ?>
                                        <span style="color: var(--text-tertiary); font-size: 11px;">—</span>
                                    <?php endif ?>
                                </td>
                                <td>
                                    <?php if ($item['verified']): ?>
                                        <span class="chip chip-green chip-sm">✓ Doğrulandı (Boyut Eşleşti)</span>
                                    <?php elseif ($item['status'] === 'size_mismatch'): ?>
                                        <span class="chip chip-yellow chip-sm">⚠️ Boyut Uyuşmazlığı</span>
                                    <?php elseif ($item['status'] === 'not_found'): ?>
                                        <span class="chip chip-red chip-sm">✕ Sunucuda Bulunamadı</span>
                                    <?php else: ?>
                                        <span class="chip chip-red chip-sm">✕ Yükleme Hatası</span>
                                    <?php endif ?>
                                </td>
                                <td style="font-size: 12px; color: var(--text-secondary); max-width: 240px;">
                                    <?= e(t($item['message'])) ?>
                                </td>
                            </tr>
                        <?php endforeach ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <div style="text-align: center; padding: 24px; color: var(--text-secondary);">
                Taranacak yerel dosya bulunamadı.
            </div>
        <?php endif ?>
    <?php else: ?>
        <div style="text-align: center; padding: 36px 16px; color: var(--text-secondary);">
            <div style="font-size: 32px; margin-bottom: 8px;">🔍</div>
            <div style="font-size: 15px; font-weight: 600; color: var(--text-primary); margin-bottom: 4px;">
                Henüz Dosya Doğrulama Raporu Çalıştırılmadı
            </div>
            <div style="font-size: 13px; max-width: 520px; margin: 0 auto 16px;">
                Yukarıdaki <strong>"Şimdi Senkronize Et &amp; Doğrula"</strong> veya <strong>"Uzak Sunucu Dosyalarını Kontrol Et"</strong> butonuna tıklayarak WebDAV sunucusundaki dosyalarınızın tam doğrulamasını ve bayt bütünlük kontrolünü gerçekleştirebilirsiniz.
            </div>
        </div>
    <?php endif ?>
</div>

<!-- ── GeneralLog.txt Canlı Terminal Konsolu ── -->
<div class="card">
    <div class="card-header-flex">
        <h3 class="card-title-lg">📜 GeneralLog.txt (Ana Sistem &amp; WebDAV Kütüğü)</h3>
        <span style="font-size: 12px; color: var(--text-tertiary);">
            Yerel Yol: <code>_private/storage/logs/GeneralLog.txt</code>
        </span>
    </div>

    <pre style="background: #1a1a24; color: #4ade80; padding: 16px; border-radius: var(--radius); font-family: 'Consolas', 'Courier New', monospace; font-size: 12px; line-height: 1.6; max-height: 420px; overflow-y: auto; white-space: pre-wrap; border: 1px solid #2d2d3d;"><?= e($generalLogContent) ?></pre>
</div>

<!-- ── Modal: WebDAV Bilgilerini Düzenleme ── -->
<div class="modal-backdrop" id="webdavSettingsModal">
    <div class="modal-box" style="max-width: 580px;">
        <div class="modal-header">
            <h3 class="modal-title">WebDAV Sunucu Bağlantı Ayarları</h3>
            <button class="modal-close-btn" type="button" id="closeSettingsModal">&times;</button>
        </div>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_webdav_settings">

            <div class="modal-body">
                <div class="form-group">
                    <label class="form-check" style="font-weight: 600; font-size: 15px;">
                        <input type="checkbox" name="webdav_enabled" value="1" <?= $currentEnabled ? 'checked' : '' ?>>
                        <span>WebDAV Entegrasyonunu Aktif Et (Otomatik Senkronizasyon Açık)</span>
                    </label>
                </div>

                <div class="form-group">
                    <label class="form-label" for="webdav_url">WebDAV Giriş Bağlantısı (URL) *</label>
                    <input 
                        type="url" 
                        class="form-control" 
                        id="webdav_url" 
                        name="webdav_url" 
                        placeholder="https://dav.sunucunuz.com/remote.php/webdav/" 
                        value="<?= e($currentUrl) ?>" 
                        required
                    >
                    <div style="font-size: 11px; color: var(--text-tertiary); margin-top: 2px;">
                        Nextcloud, ownCloud, cPanel WebDAV veya özel WebDAV uç noktası adresi.
                    </div>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="webdav_username">WebDAV Kullanıcı Adı *</label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="webdav_username" 
                            name="webdav_username" 
                            placeholder="kullanici_adi" 
                            value="<?= e($currentUsername) ?>" 
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="webdav_root_dir">Proje klasörü</label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="webdav_root_dir" 
                            name="webdav_root_dir" 
                            placeholder="Proje Yedekleri/site-adi" 
                            value="<?= e($currentRootDir) ?>"
                        >
                        <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 4px;">Kayıtlar bu klasörün logs, gece yedekleri yedekler alt klasörüne gider. "logs" yazılıysa eski düzen kullanılır (kökte logs).</div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="webdav_password">
                        WebDAV Şifresi
                        <?php if ($hasPassword): ?>
                            <span style="font-weight: normal; color: var(--text-tertiary);">(Boş bırakırsanız mevcut şifre korunur)</span>
                        <?php else: ?>
                            <span style="font-weight: normal; color: var(--danger);">(Zorunlu)</span>
                        <?php endif ?>
                    </label>
                    <input 
                        type="password" 
                        class="form-control" 
                        id="webdav_password" 
                        name="webdav_password" 
                        placeholder="<?= $hasPassword ? 'Mevcut şifre korunuyor (Değiştirmek için yazın)' : 'WebDAV şifrenizi girin' ?>" 
                        autocomplete="new-password"
                        <?= $hasPassword ? '' : 'required' ?>
                    >
                    <div style="font-size: 11px; color: var(--text-tertiary); margin-top: 2px;">
                        Şifreniz sunucu tarafında AES-256 anahtarıyla şifrelenerek veritabanına kaydedilir.
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelSettings">İptal</button>
                <button type="submit" class="btn btn-primary">Kaydet &amp; Bağlantıyı Test Et</button>
            </div>
        </form>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const modal = document.getElementById('webdavSettingsModal');
    const openBtn = document.getElementById('openSettingsModalBtn');
    const closeBtn = document.getElementById('closeSettingsModal');
    const cancelBtn = document.getElementById('btnCancelSettings');

    if (openBtn) openBtn.addEventListener('click', function () { modal.classList.add('show'); });
    if (closeBtn) closeBtn.addEventListener('click', function () { modal.classList.remove('show'); });
    if (cancelBtn) cancelBtn.addEventListener('click', function () { modal.classList.remove('show'); });
});
</script>

<?php page_foot(); ?>
