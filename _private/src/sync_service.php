<?php
declare(strict_types=1);

require_once __DIR__ . '/webdav.php';

/**
 * Dosya, Rapor ve Görsel Senkronizasyon Servisi
 * Yerel depolama ve WebDAV uzak sunucu entegrasyonunu yönetir.
 */

function get_logs_dir(): string {
    $dir = __DIR__ . '/../storage/logs/';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

/**
 * Ana GeneralLog.txt kütüğüne kayıt ekler ve WebDAV'a senkronize eder
 */
function append_general_log(string $type, string $username, string $desc, array $details = []): void {
    $logsDir = get_logs_dir();
    $logFile = $logsDir . 'GeneralLog.txt';

    $now = date('Y-m-d H:i:s');
    $ip = client_ip();
    $detStr = !empty($details) ? ' | ' . json_encode($details, JSON_UNESCAPED_UNICODE) : '';
    $line = "[{$now}] [{$type}] | Kullanıcı: {$username} | {$desc} | IP: {$ip}{$detStr}" . PHP_EOL;

    // 1. Yerel kütüğe ekle
    file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);

    // 2. WebDAV uzak sunucuya aktar
    $dav = new WebDavClient();
    if ($dav->isEnabled()) {
        try {
            $dav->uploadFile($logFile, 'logs/GeneralLog.txt');
        } catch (\Throwable $t) {}
    }
}

/**
 * Excel Raporunu ve Rapor Günlüğünü Klasörleyip WebDAV'a Aktarır
 * Format:
 * /logs/raporlar/{kullanici}_{tarih}_{raporId}/
 *   - rapor_sifreli.zip
 *   - log.txt
 */
function bundle_and_sync_report(
    int $reportId,
    string $reqUsername,
    string $dateFrom,
    string $dateTo,
    string $roomName,
    string $xlsxContent,
    string $zipPath,
    string $password,
    string $adminUsername
): string {
    $dateTag = date('Ymd_His');
    $safeUser = preg_replace('/[^a-zA-Z0-9_\-]/', '_', $reqUsername);
    $folderName = "{$safeUser}_{$dateTag}_{$reportId}";

    $reportsDir = get_logs_dir() . 'raporlar/' . $folderName . '/';
    if (!is_dir($reportsDir)) {
        mkdir($reportsDir, 0755, true);
    }

    // 1. log.txt oluştur
    $now = date('Y-m-d H:i:s');
    $ip = client_ip();
    $ua = parse_user_agent($_SERVER['HTTP_USER_AGENT'] ?? '');
    
    $logContent = "=====================================================" . PHP_EOL;
    $logContent .= "SALON ETKİNLİK RAPORU DÖKÜM GÜNLÜĞÜ" . PHP_EOL;
    $logContent .= "=====================================================" . PHP_EOL;
    $logContent .= "Rapor Kayıt No    : #{$reportId}" . PHP_EOL;
    $logContent .= "Talep Eden        : {$reqUsername}" . PHP_EOL;
    $logContent .= "Onaylayan Yönetici: {$adminUsername}" . PHP_EOL;
    $logContent .= "Oluşturulma Tarihi: {$now}" . PHP_EOL;
    $logContent .= "Seçilen Kapsam    : {$roomName}" . PHP_EOL;
    $logContent .= "Tarih Aralığı     : {$dateFrom} — {$dateTo}" . PHP_EOL;
    $logContent .= "IP Adresi         : {$ip}" . PHP_EOL;
    $logContent .= "İşletim Sistemi   : {$ua['os']} ({$ua['device_type']})" . PHP_EOL;
    $logContent .= "Tarayıcı          : {$ua['browser']}" . PHP_EOL;
    $logContent .= "=====================================================" . PHP_EOL;
    file_put_contents($reportsDir . 'log.txt', $logContent);

    // 2. Şifresiz Excel kopyası artık saklanmaz (zip şifresini anlamsız kılıyordu); yalnızca şifreli zip arşivlenir

    // 3. Şifreli ZIP'i kopyala
    if (file_exists($zipPath)) {
        copy($zipPath, $reportsDir . 'rapor_sifreli.zip');
    }

    // 4. WebDAV Uzak Sunucusuna Klasör ve Dosyaları Gönder ve Doğrula
    $dav = new WebDavClient();
    $davVerified = false;
    if ($dav->isEnabled()) {
        try {
            $remoteFolder = "logs/raporlar/{$folderName}/";
            $dav->ensureDirectory($remoteFolder);
            $v1 = $dav->uploadAndVerify($reportsDir . 'log.txt', $remoteFolder . 'log.txt');
            $v2 = ['verified' => true];
            $v3 = ['verified' => true];
            if (file_exists($reportsDir . 'rapor_sifreli.zip')) {
                $v3 = $dav->uploadAndVerify($reportsDir . 'rapor_sifreli.zip', $remoteFolder . 'rapor_sifreli.zip');
            }
            $davVerified = ($v1['verified'] && $v2['verified'] && $v3['verified']);
        } catch (\Throwable $t) {}
    }

    // 5. GeneralLog.txt'ye işle
    append_general_log(
        'RAPOR',
        $reqUsername,
        "Excel Raporu Üretildi: «{$roomName}» ({$dateFrom} - {$dateTo})",
        [
            'rapor_id'  => $reportId,
            'klasor'    => "logs/raporlar/{$folderName}/",
            'onaylayan' => $adminUsername,
            'webdav'    => $dav->isEnabled() ? ($davVerified ? 'Yüklendi & Doğrulandı (Tam Eşleşme)' : 'Yüklendi fakat doğrulama uyarısı') : 'Yerel saklandı'
        ]
    );

    return $folderName;
}

/**
 * Yüklenen görseller doğrudan WebDAV'a (Proje klasörü/yuklemeler/) gider, sitede tutulmaz.
 * file_path hem uzaktaki yol hem de bekleme yeri: WebDAV'a ulaşılamazsa dosya _private/storage/<file_path>
 * altında bekler, move_pending_uploads() sonra taşır. v20 öncesi görseller (logs/gorseller/...) olduğu gibi kalır.
 */
const UPLOAD_PREFIX = 'yuklemeler/';

function storage_dir(): string { return dirname(__DIR__) . '/storage/'; }

/** Dosyayı WebDAV'a koyar; boyutu doğrulanınca yerel kopyayı siler. Başarıda uzak yolu döner. */
function upload_to_dav(WebDavClient $dav, string $relPath): ?string {
    $local = storage_dir() . $relPath;
    try {
        $r = $dav->uploadAndVerify($local, $relPath);
    } catch (\Throwable $t) { return null; }
    if (empty($r['success']) || empty($r['verified'])) return null;
    @unlink($local);
    return $relPath;
}

/** Bekleyen yüklemeleri WebDAV'a taşır (yeni yüklemede ve 5 dakikalık işte çalışır). */
function move_pending_uploads(int $limit = 20): int {
    $dav = new WebDavClient();
    if (!$dav->isEnabled()) return 0;
    $st = db()->prepare("SELECT id, file_path FROM attachments WHERE webdav_url IS NULL AND file_path LIKE ? ORDER BY id LIMIT $limit");
    $st->execute([UPLOAD_PREFIX . '%']);
    $n = 0;
    foreach ($st->fetchAll() as $row) {
        if (!is_file(storage_dir() . $row['file_path'])) continue;
        if (($url = upload_to_dav($dav, $row['file_path'])) === null) break; // still unreachable: try next time
        db()->prepare('UPDATE attachments SET webdav_url=? WHERE id=?')->execute([$url, $row['id']]);
        @rmdir(dirname(storage_dir() . $url)); // only when empty
        $n++;
    }
    if ($n) append_general_log('GORSEL_TASINDI', 'sistem', "$n bekleyen görsel WebDAV'a taşındı");
    return $n;
}

function save_and_sync_images(string $entityType, int $entityId, string $username, array $files): array {
    if (empty($files['name']) || !is_array($files['name'])) {
        return [];
    }

    $folderName = "kayit_{$entityId}_" . date('Ymd_His');
    $relFolder = UPLOAD_PREFIX . "gorseller/{$folderName}/";
    $localDir = storage_dir() . $relFolder;
    if (!is_dir($localDir)) {
        mkdir($localDir, 0755, true);
    }

    $dav = new WebDavClient();
    $davEnabled = $dav->isEnabled();
    if ($davEnabled) {
        try { move_pending_uploads(); } catch (\Throwable $t) {}
    }

    $saved = [];
    $allowedExts = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    $fileCount = count($files['name']);
    $fileNamesList = [];
    $pending = 0;

    for ($i = 0; $i < $fileCount; $i++) {
        if ($files['error'][$i] !== UPLOAD_ERR_OK) continue;

        $origName = $files['name'][$i];
        $tmpPath  = $files['tmp_name'][$i];
        $size     = (int)$files['size'][$i];
        $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        if (!in_array($ext, $allowedExts, true)) continue;
        if ($size <= 0 || $size > 10 * 1024 * 1024) continue; // en fazla 10 MB

        // Uzantıya değil içeriğe bak: gerçekten resim değilse (ör. adı .jpg olan HTML) kabul etme
        $imgInfo = @getimagesize($tmpPath);
        $imgMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        if ($imgInfo === false || !isset($imgMimes[$imgInfo['mime']])) continue;
        $ext = $imgMimes[$imgInfo['mime']];

        $newFileName = 'gorsel_' . ($i + 1) . '.' . $ext;
        $relPath = $relFolder . $newFileName;

        if (move_uploaded_file($tmpPath, storage_dir() . $relPath)) {
            $webdavUrl = $davEnabled ? upload_to_dav($dav, $relPath) : null;
            if ($webdavUrl === null) $pending++;

            // DB'ye kaydet
            try {
                $uid = $_SESSION['uid'] ?? null;
                $st = db()->prepare("INSERT INTO attachments (entity_type, entity_id, file_name, file_path, webdav_url, file_size, mime_type, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $st->execute([$entityType, $entityId, $newFileName, $relPath, $webdavUrl, $size, $imgInfo['mime'], $uid]);
                $savedId = (int)db()->lastInsertId();
                $saved[] = [
                    'id'        => $savedId,
                    'file_name' => $newFileName,
                    'path'      => $relPath,
                    'url'       => 'image_view.php?id=' . $savedId,
                    'verified'  => $webdavUrl !== null
                ];
                $fileNamesList[] = $newFileName . ($webdavUrl !== null ? ' (✓ WebDAV)' : ' (bekliyor)');
            } catch (\Throwable $t) {}
        }
    }
    @rmdir($localDir); // empty when every file went to WebDAV

    if (!empty($saved)) {
        append_general_log(
            'GORSEL',
            $username,
            "Görseller Yüklendi (Kayıt #{$entityId} - {$entityType})",
            [
                'kayit_id'  => $entityId,
                'tur'       => $entityType,
                'klasor'    => $relFolder,
                'dosyalar'  => implode(', ', $fileNamesList),
                'webdav'    => $pending ? "$pending dosya sitede bekliyor, WebDAV'a sonra taşınacak" : "WebDAV'a yüklendi"
            ]
        );
    }

    return $saved;
}

/**
 * Belirli bir kayıt için eklenmiş görselleri getirir
 */
function get_entity_attachments(string $entityType, int $entityId): array {
    try {
        $st = db()->prepare("SELECT * FROM attachments WHERE entity_type=? AND entity_id=? ORDER BY id ASC");
        $st->execute([$entityType, $entityId]);
        return $st->fetchAll();
    } catch (\Throwable $t) {
        return [];
    }
}

/**
 * Yerel logs/ altındaki senkronize edilecek tüm dosyaların listesini döner
 * @return array<int, array{type: string, file_name: string, local_path: string, remote_path: string, local_size: int, modified_at: string}>
 */
function scan_all_local_sync_files(): array {
    $logsDir = get_logs_dir();
    $list = [];

    // 1. GeneralLog.txt
    $genLog = $logsDir . 'GeneralLog.txt';
    if (file_exists($genLog)) {
        $list[] = [
            'type'        => 'Kütük (Log)',
            'file_name'   => 'GeneralLog.txt',
            'local_path'  => $genLog,
            'remote_path' => 'logs/GeneralLog.txt',
            'local_size'  => filesize($genLog),
            'modified_at' => date('Y-m-d H:i:s', filemtime($genLog))
        ];
    }

    // 2. Raporlar
    $repDir = $logsDir . 'raporlar/';
    if (is_dir($repDir)) {
        $rFolders = array_diff(scandir($repDir) ?: [], ['.', '..']);
        foreach ($rFolders as $rf) {
            $rfPath = $repDir . $rf . '/';
            if (is_dir($rfPath)) {
                $files = array_diff(scandir($rfPath) ?: [], ['.', '..']);
                foreach ($files as $f) {
                    $fPath = $rfPath . $f;
                    if (is_file($fPath)) {
                        $list[] = [
                            'type'        => 'Rapor Arşivi',
                            'file_name'   => "raporlar/{$rf}/{$f}",
                            'local_path'  => $fPath,
                            'remote_path' => "logs/raporlar/{$rf}/{$f}",
                            'local_size'  => filesize($fPath),
                            'modified_at' => date('Y-m-d H:i:s', filemtime($fPath))
                        ];
                    }
                }
            }
        }
    }

    // 3. Görseller
    $gorDir = $logsDir . 'gorseller/';
    if (is_dir($gorDir)) {
        $gFolders = array_diff(scandir($gorDir) ?: [], ['.', '..']);
        foreach ($gFolders as $gf) {
            $gfPath = $gorDir . $gf . '/';
            if (is_dir($gfPath)) {
                $files = array_diff(scandir($gfPath) ?: [], ['.', '..']);
                foreach ($files as $f) {
                    $fPath = $gfPath . $f;
                    if (is_file($fPath)) {
                        $list[] = [
                            'type'        => 'Arıza Görseli',
                            'file_name'   => "gorseller/{$gf}/{$f}",
                            'local_path'  => $fPath,
                            'remote_path' => "logs/gorseller/{$gf}/{$f}",
                            'local_size'  => filesize($fPath),
                            'modified_at' => date('Y-m-d H:i:s', filemtime($fPath))
                        ];
                    }
                }
            }
        }
    }

    return $list;
}

/**
 * Tüm yerel dosyaları WebDAV uzak sunucuya aktarır ve/veya sunucuda varlık-boyut doğrulamasını yapar.
 * @param bool $uploadFirst true ise önce PUT ile yükler sonra kontrol eder; false ise sadece kontrol (dry-check) yapar.
 */
function perform_full_sync_and_verify(bool $uploadFirst = true): array {
    $dav = new WebDavClient();
    if (!$dav->isEnabled()) {
        return [
            'success'   => false,
            'action'    => $uploadFirst ? 'upload_and_verify' : 'verify_only',
            'timestamp' => date('Y-m-d H:i:s'),
            'message'   => 'WebDAV sunucu entegrasyonu aktif değil veya bağlantı bilgileri girilmemiş.',
            'total'     => 0,
            'verified'  => 0,
            'mismatch'  => 0,
            'failed'    => 0,
            'items'     => []
        ];
    }

    $files = scan_all_local_sync_files();
    $items = [];
    $verifiedCount = 0;
    $mismatchCount = 0;
    $failedCount = 0;

    foreach ($files as $f) {
        $localPath  = $f['local_path'];
        $remotePath = $f['remote_path'];
        $res = null;

        // GeneralLog changes on every action and its upload after each line is best effort, so a check of
        // the old remote copy says nothing: send the current one first, then check it (also in Dry-Check).
        if ($uploadFirst || $f['file_name'] === 'GeneralLog.txt') {
            // Klasör yapısını garanti et
            $rDir = dirname($remotePath);
            if ($rDir !== '.' && $rDir !== '') {
                $dav->ensureDirectory($rDir);
            }
            $res = $dav->uploadAndVerify($localPath, $remotePath);
        } else {
            // Sadece uzak kontrol
            $res = $dav->verifyFile($localPath, $remotePath);
        }

        $status = $res['status'];
        if ($res['verified']) {
            $verifiedCount++;
        } elseif ($status === 'size_mismatch') {
            $mismatchCount++;
        } else {
            $failedCount++;
        }

        $items[] = [
            'type'        => $f['type'],
            'file_name'   => $f['file_name'],
            'remote_path' => $remotePath,
            'local_size'  => $f['local_size'],
            'remote_size' => $res['remote_size'],
            'status'      => $status,
            'verified'    => $res['verified'],
            'message'     => $res['message'],
            'http_code'   => $res['http_code']
        ];
    }

    $summary = [
        'success'   => ($failedCount === 0 && $mismatchCount === 0),
        'action'    => $uploadFirst ? 'upload_and_verify' : 'verify_only',
        'timestamp' => date('Y-m-d H:i:s'),
        'total'     => count($files),
        'verified'  => $verifiedCount,
        'mismatch'  => $mismatchCount,
        'failed'    => $failedCount,
        'items'     => $items
    ];

    // Raporu veritabanına kaydet (sayfa yenilense de korunsun)
    try {
        set_setting('webdav_last_sync_report', json_encode($summary, JSON_UNESCAPED_UNICODE));
        set_setting('webdav_last_sync_at', $summary['timestamp']);
    } catch (\Throwable $t) {}

    return $summary;
}
