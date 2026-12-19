<?php
declare(strict_types=1);

require_once __DIR__ . '/webdav.php';

/**
 * File, report and photo sync service
 * Manages local storage and the remote WebDAV server.
 */

function get_logs_dir(): string {
    $dir = __DIR__ . '/../storage/logs/';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

/**
 * Adds an entry to the main GeneralLog.txt and syncs it to WebDAV
 */
function append_general_log(string $type, string $username, string $desc, array $details = []): void {
    $logsDir = get_logs_dir();
    $logFile = $logsDir . 'GeneralLog.txt';

    $now = date('Y-m-d H:i:s');
    $ip = client_ip();
    $detStr = !empty($details) ? ' | ' . json_encode($details, JSON_UNESCAPED_UNICODE) : '';
    $line = "[{$now}] [{$type}] | User: {$username} | {$desc} | IP: {$ip}{$detStr}" . PHP_EOL;

    // 1. Add to the local log
    file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);

    // 2. Send to the remote WebDAV server
    $dav = new WebDavClient();
    if ($dav->isEnabled()) {
        try {
            $dav->uploadFile($logFile, 'logs/GeneralLog.txt');
        } catch (\Throwable $t) {}
    }
}

/**
 * Files the Excel report and the report log into a folder and sends them to WebDAV
 * Format:
 * /logs/raporlar/{user}_{date}_{reportId}/
 *   - report_encrypted.zip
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

    // 1. create log.txt
    $now = date('Y-m-d H:i:s');
    $ip = client_ip();
    $ua = parse_user_agent($_SERVER['HTTP_USER_AGENT'] ?? '');
    
    $logContent = "=====================================================" . PHP_EOL;
    $logContent .= "HALL EVENT REPORT EXPORT LOG" . PHP_EOL;
    $logContent .= "=====================================================" . PHP_EOL;
    $logContent .= "Report No         : #{$reportId}" . PHP_EOL;
    $logContent .= "Requested by      : {$reqUsername}" . PHP_EOL;
    $logContent .= "Approved by       : {$adminUsername}" . PHP_EOL;
    $logContent .= "Created at        : {$now}" . PHP_EOL;
    $logContent .= "Scope             : {$roomName}" . PHP_EOL;
    $logContent .= "Date range        : {$dateFrom} — {$dateTo}" . PHP_EOL;
    $logContent .= "IP address        : {$ip}" . PHP_EOL;
    $logContent .= "Operating system  : {$ua['os']} ({$ua['device_type']})" . PHP_EOL;
    $logContent .= "Browser           : {$ua['browser']}" . PHP_EOL;
    $logContent .= "=====================================================" . PHP_EOL;
    file_put_contents($reportsDir . 'log.txt', $logContent);

    // 2. An unencrypted Excel copy is no longer kept (it defeated the zip password); only the encrypted zip is archived

    // 3. Copy the encrypted ZIP
    if (file_exists($zipPath)) {
        copy($zipPath, $reportsDir . 'report_encrypted.zip');
    }

    // 4. Send the folder and files to the remote WebDAV server and verify them
    $dav = new WebDavClient();
    $davVerified = false;
    if ($dav->isEnabled()) {
        try {
            $remoteFolder = "logs/raporlar/{$folderName}/";
            $dav->ensureDirectory($remoteFolder);
            $v1 = $dav->uploadAndVerify($reportsDir . 'log.txt', $remoteFolder . 'log.txt');
            $v2 = ['verified' => true];
            $v3 = ['verified' => true];
            if (file_exists($reportsDir . 'report_encrypted.zip')) {
                $v3 = $dav->uploadAndVerify($reportsDir . 'report_encrypted.zip', $remoteFolder . 'report_encrypted.zip');
            }
            $davVerified = ($v1['verified'] && $v2['verified'] && $v3['verified']);
        } catch (\Throwable $t) {}
    }

    // 5. Write to GeneralLog.txt
    append_general_log(
        'REPORT',
        $reqUsername,
        "Excel report created: «{$roomName}» ({$dateFrom} - {$dateTo})",
        [
            'report_id' => $reportId,
            'folder'    => "logs/raporlar/{$folderName}/",
            'approved_by' => $adminUsername,
            'webdav'    => $dav->isEnabled() ? ($davVerified ? 'Uploaded & Verified (Exact Match)' : 'Uploaded but with a verification warning') : 'Stored locally'
        ]
    );

    return $folderName;
}

/**
 * Uploaded photos go straight to WebDAV (Project folder/yuklemeler/) and are not kept on the site.
 * file_path is both the remote path and the waiting place: if WebDAV cannot be reached, the file waits under
 * _private/storage/<file_path> and move_pending_uploads() moves it later. Photos from before v20 (logs/gorseller/...) stay as they are.
 */
const UPLOAD_PREFIX = 'yuklemeler/';

function storage_dir(): string { return dirname(__DIR__) . '/storage/'; }

/** Puts the file on WebDAV; deletes the local copy once the size is verified. Returns the remote path on success. */
function upload_to_dav(WebDavClient $dav, string $relPath): ?string {
    $local = storage_dir() . $relPath;
    try {
        $r = $dav->uploadAndVerify($local, $relPath);
    } catch (\Throwable $t) { return null; }
    if (empty($r['success']) || empty($r['verified'])) return null;
    @unlink($local);
    return $relPath;
}

/** Moves waiting uploads to WebDAV (runs at a new upload and in the 5-minute job). */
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
    if ($n) append_general_log('PHOTOS_MOVED', 'system', "$n waiting photos moved to WebDAV");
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
        if ($size <= 0 || $size > 10 * 1024 * 1024) continue; // at most 10 MB

        // Check the content, not the extension: reject a file that is not really an image (e.g. HTML named .jpg)
        $imgInfo = @getimagesize($tmpPath);
        $imgMimes = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        if ($imgInfo === false || !isset($imgMimes[$imgInfo['mime']])) continue;
        $ext = $imgMimes[$imgInfo['mime']];

        $newFileName = 'photo_' . ($i + 1) . '.' . $ext;
        $relPath = $relFolder . $newFileName;

        if (move_uploaded_file($tmpPath, storage_dir() . $relPath)) {
            $webdavUrl = $davEnabled ? upload_to_dav($dav, $relPath) : null;
            if ($webdavUrl === null) $pending++;

            // Save to the database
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
                $fileNamesList[] = $newFileName . ($webdavUrl !== null ? ' (✓ WebDAV)' : ' (waiting)');
            } catch (\Throwable $t) {}
        }
    }
    @rmdir($localDir); // empty when every file went to WebDAV

    if (!empty($saved)) {
        append_general_log(
            'PHOTOS',
            $username,
            "Photos uploaded (record #{$entityId} - {$entityType})",
            [
                'kayit_id'  => $entityId,
                'kind'      => $entityType,
                'folder'    => $relFolder,
                'files'     => implode(', ', $fileNamesList),
                'webdav'    => $pending ? "$pending files wait on the site and move to WebDAV later" : "uploaded to WebDAV"
            ]
        );
    }

    return $saved;
}

/**
 * Returns the photos attached to a given record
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
 * Returns the list of all files under the local logs/ folder that need syncing
 * @return array<int, array{type: string, file_name: string, local_path: string, remote_path: string, local_size: int, modified_at: string}>
 */
function scan_all_local_sync_files(): array {
    $logsDir = get_logs_dir();
    $list = [];

    // 1. GeneralLog.txt
    $genLog = $logsDir . 'GeneralLog.txt';
    if (file_exists($genLog)) {
        $list[] = [
            'type'        => 'Log',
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
                            'type'        => 'Report Archive',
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

    // 3. Photos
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
                            'type'        => 'Fault Image',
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
 * Sends all local files to the remote WebDAV server and/or verifies that they exist there with the right size.
 * @param bool $uploadFirst true: upload with PUT first, then check; false: check only (dry-check).
 */
function perform_full_sync_and_verify(bool $uploadFirst = true): array {
    $dav = new WebDavClient();
    if (!$dav->isEnabled()) {
        return [
            'success'   => false,
            'action'    => $uploadFirst ? 'upload_and_verify' : 'verify_only',
            'timestamp' => date('Y-m-d H:i:s'),
            'message'   => 'The WebDAV server integration is not active or the connection details are missing.',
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
            // Make sure the folder structure exists
            $rDir = dirname($remotePath);
            if ($rDir !== '.' && $rDir !== '') {
                $dav->ensureDirectory($rDir);
            }
            $res = $dav->uploadAndVerify($localPath, $remotePath);
        } else {
            // Remote check only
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

    // Save the report to the database (so it survives a page reload)
    try {
        set_setting('webdav_last_sync_report', json_encode($summary, JSON_UNESCAPED_UNICODE));
        set_setting('webdav_last_sync_at', $summary['timestamp']);
    } catch (\Throwable $t) {}

    return $summary;
}
