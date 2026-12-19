<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';
require __DIR__ . '/_private/src/sync_service.php';

secure_start();
// Plain 404 for anyone without permission, visitors included (a redirect to the sign-in page would reveal that the page exists)
require_can('webdav', 'view');

/** Translates the saved test message; the technical detail at the end of a connection error (curl/HTTP) stays as it is. */
function webdav_msg(string $m): string {
    $p = 'Connection Error: Could not reach the WebDAV server.';
    return str_starts_with($m, $p) ? t($p) . substr($m, strlen($p)) : t($m);
}

$success = '';
$errors  = [];
$action  = $_POST['action'] ?? '';

// ── Helper: readable file sizes ──
function format_bytes(?int $bytes): string {
    if ($bytes === null) return '—';
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
    return round($bytes / 1048576, 2) . ' MB';
}

$syncReport = null;

// ── POST ACTIONS ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();

    // 1. Save / update the WebDAV settings
    if ($action === 'save_webdav_settings') {
        $url      = trim((string)($_POST['webdav_url'] ?? ''));
        $username = trim((string)($_POST['webdav_username'] ?? ''));
        $password = (string)($_POST['webdav_password'] ?? '');
        $rootDir  = trim((string)($_POST['webdav_root_dir'] ?? 'logs'));
        $enabled  = isset($_POST['webdav_enabled']) ? '1' : '0';

        if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) {
            $errors[] = 'Please enter a valid WebDAV URL (e.g. https://dav.example.com/webdav/).';
        }

        if (empty($errors)) {
            set_setting('webdav_enabled', $enabled);
            set_setting('webdav_url', $url);
            set_setting('webdav_username', $username);
            set_setting('webdav_root_dir', $rootDir ?: 'logs');

            // If a password was entered, encrypt it with AES-256 and save it
            if ($password !== '') {
                $encryptedPass = encrypt_secret($password);
                set_setting('webdav_password', $encryptedPass);
            }

            audit('webdav_settings_update', 'settings', [
                'url'      => $url,
                'username' => $username,
                'enabled'  => $enabled === '1'
            ]);
            append_general_log('WEBDAV_SETTINGS', $_SESSION['username'] ?? 'admin', "WebDAV Settings Updated", ['url' => $url]);

            $success = 'The WebDAV connection settings were saved. Your password was encrypted on the server with AES-256.';

            // Test automatically after saving
            $dav = new WebDavClient();
            $dav->testConnection();
        }
    }

    // 2. Live connection test
    if ($action === 'test_connection') {
        $dav = new WebDavClient();
        $testRes = $dav->testConnection();
        if ($testRes['success']) {
            $success = $testRes['message'];
        } else {
            $errors[] = webdav_msg($testRes['message']);
        }
    }

    // 3. Manual sync (send all files to WebDAV and verify)
    if ($action === 'manual_sync') {
        $dav = new WebDavClient();
        if (!$dav->isEnabled()) {
            $errors[] = 'The WebDAV integration is not active. Please save the settings and enable it first.';
        } else {
            $syncReport = perform_full_sync_and_verify(true);
            if ($syncReport['success']) {
                $success = "Manual sync and file verification completed! All {$syncReport['total']} files were uploaded to the remote WebDAV server and their byte sizes verified as an exact match.";
            } else {
                $errors[] = "Sync completed but some files have verification problems ({$syncReport['verified']}/{$syncReport['total']} verified, {$syncReport['mismatch']} size differences, {$syncReport['failed']} missing). See the detailed check table below.";
            }
            audit('webdav_manual_sync', 'webdav', ['total' => $syncReport['total'] ?? 0, 'verified' => $syncReport['verified'] ?? 0]);
            append_general_log('WEBDAV_SYNC', $_SESSION['username'] ?? 'admin', "Manual sync and verification done ({$syncReport['verified']}/{$syncReport['total']} verified)");
        }
    }

    // 4. Verification / integrity check only (dry-check, uploads nothing)
    if ($action === 'verify_only') {
        $dav = new WebDavClient();
        if (!$dav->isEnabled()) {
            $errors[] = 'The WebDAV integration is not active. Please save the settings and enable it first.';
        } else {
            $syncReport = perform_full_sync_and_verify(false);
            if ($syncReport['success']) {
                $success = "WebDAV server file integrity check completed! All {$syncReport['total']} files exist on the remote server and their sizes exactly match the local files.";
            } else {
                $errors[] = "File check completed: {$syncReport['verified']}/{$syncReport['total']} files verified ({$syncReport['mismatch']} size mismatches, {$syncReport['failed']} not found on the server).";
            }
            append_general_log('WEBDAV_CHECK', $_SESSION['username'] ?? 'admin', "Remote file check done ({$syncReport['verified']}/{$syncReport['total']} verified)");
        }
    }
}

// ── Load the saved report ──
if ($syncReport === null) {
    $lastReportJson = get_setting('webdav_last_sync_report');
    if (!empty($lastReportJson)) {
        $syncReport = json_decode($lastReportJson, true);
    }
}

// ── Fetch the current settings ──
$davClient = new WebDavClient();
$currentUrl      = get_setting('webdav_url', (string)(cfg()['webdav']['base_url'] ?? ''));
$currentUsername = get_setting('webdav_username', (string)(cfg()['webdav']['username'] ?? ''));
$currentRootDir  = get_setting('webdav_root_dir', (string)(cfg()['webdav']['root_dir'] ?? 'logs'));
$currentEnabled  = get_setting('webdav_enabled', (string)(cfg()['webdav']['enabled'] ? '1' : '0')) === '1';
$hasPassword     = (get_setting('webdav_password') !== null && get_setting('webdav_password') !== '') || !empty(cfg()['webdav']['password']);

$lastStatus  = get_setting('webdav_last_test_status', 'unknown');
$lastMessage = get_setting('webdav_last_test_message', 'No connection test has been run yet.');
$lastTestAt  = get_setting('webdav_last_test_at');

$logsDir = get_logs_dir();
$generalLogPath = $logsDir . 'GeneralLog.txt';
$generalLogContent = file_exists($generalLogPath) ? file_get_contents($generalLogPath) : t('No log entries yet.');

page_head('WebDAV Status', 'webdav');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">WebDAV Integration</h1>
        <div class="page-subtitle">Cloud file backup and sync</div>
    </div>
    <div style="display: flex; gap: 8px; flex-wrap: wrap;">
        <form method="post" style="display: inline; margin: 0;">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="test_connection">
            <button type="submit" class="btn btn-secondary">
                ⚡ Test
            </button>
        </form>
        <button type="button" class="btn btn-primary" id="openSettingsModalBtn">
            ✏️ Edit Settings
        </button>
    </div>
</div>

<?php if ($success): ?>
    <div class="alert alert-success"><?= e(t($success)) ?></div>
<?php endif ?>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-error"><?= e(t($err)) ?></div>
<?php endforeach ?>

<!-- ── LIVE STATUS CARD ── -->
<div class="card" style="padding: 20px; margin-bottom: 20px;">
    <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 14px;">
        <div style="display: flex; align-items: center; gap: 14px;">
            <?php if (!$currentEnabled): ?>
                <div style="width: 14px; height: 14px; border-radius: 50%; background: #9aa0a6;"></div>
                <div>
                    <h2 style="font-size: 18px; font-weight: 600; color: var(--text-secondary); margin: 0;">
                        WebDAV Inactive (Disabled)
                    </h2>
                    <p style="font-size: 13px; color: var(--text-tertiary); margin-top: 2px;">
                        Images and reports are archived on the local disk.
                    </p>
                </div>
            <?php elseif ($lastStatus === 'connected'): ?>
                <div style="width: 14px; height: 14px; border-radius: 50%; background: #188038; box-shadow: 0 0 10px rgba(24,128,56,0.8);"></div>
                <div>
                    <h2 style="font-size: 18px; font-weight: 600; color: var(--success); margin: 0;">
                        Connection Active &amp; Healthy
                    </h2>
                    <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">
                        Connected to the remote server. Files are being transferred.
                    </p>
                </div>
            <?php elseif ($lastStatus === 'auth_failed'): ?>
                <div style="width: 14px; height: 14px; border-radius: 50%; background: #ea8600;"></div>
                <div>
                    <h2 style="font-size: 18px; font-weight: 600; color: var(--warn); margin: 0;">
                        Authorization Error
                    </h2>
                    <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">
                        The username or password was rejected by the server.
                    </p>
                </div>
            <?php else: ?>
                <div style="width: 14px; height: 14px; border-radius: 50%; background: #d93025;"></div>
                <div>
                    <h2 style="font-size: 18px; font-weight: 600; color: var(--danger); margin: 0;">
                        Connection Error
                    </h2>
                    <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">
                        Could not reach the WebDAV server address.
                    </p>
                </div>
            <?php endif ?>
        </div>

        <div style="font-size: 12px; color: var(--text-tertiary);">
            <div>Last Test: <strong><?= $lastTestAt ? e($lastTestAt) : 'Not done yet' ?></strong></div>
            <?php if ($lastMessage && $lastMessage !== 'No connection test has been run yet.'): ?>
                <div style="margin-top: 2px; max-width: 280px; font-style: italic;"><?= e(webdav_msg($lastMessage)) ?></div>
            <?php endif ?>
        </div>
    </div>
</div>

<!-- ── INFO AND ACTION CARDS ── -->
<div class="form-row-2 form-row" style="margin-bottom: 20px;">
    <!-- Info card -->
    <div class="card">
        <div class="card-header-flex">
            <h3 class="card-title-lg">Connection Details</h3>
            <span class="chip <?= $currentEnabled ? 'chip-green' : 'chip-grey' ?>">
                <?= $currentEnabled ? 'Active' : 'Inactive' ?>
            </span>
        </div>

        <div style="display: grid; gap: 12px; font-size: 14px;">
            <div>
                <div style="font-size: 12px; color: var(--text-secondary);">Server Address (URL):</div>
                <div style="font-family: monospace; font-size: 13px; word-break: break-all; color: var(--primary); margin-top: 2px;">
                    <?= !empty($currentUrl) ? e($currentUrl) : '<em>Not set</em>' ?>
                </div>
            </div>

            <div style="display: flex; justify-content: space-between; align-items: center;">
                <div>
                    <div style="font-size: 12px; color: var(--text-secondary);">Username:</div>
                    <div style="font-weight: 600; margin-top: 2px;">
                        <?= !empty($currentUsername) ? e($currentUsername) : '<em>Not set</em>' ?>
                    </div>
                </div>
                <div>
                    <div style="font-size: 12px; color: var(--text-secondary);">Root Folder:</div>
                    <div style="font-family: monospace; font-size: 13px; margin-top: 2px;">
                        /<?= e($currentRootDir) ?>/
                    </div>
                </div>
            </div>

            <div>
                <div style="font-size: 12px; color: var(--text-secondary);">Password:</div>
                <div style="display: flex; align-items: center; gap: 8px; margin-top: 2px;">
                    <span style="font-family: monospace; font-size: 15px; letter-spacing: 2px; color: var(--text-secondary);">
                        <?= $hasPassword ? '••••••••••••' : '<em>Not set</em>' ?>
                    </span>
                    <?php if ($hasPassword): ?>
                        <span class="chip chip-blue chip-sm">AES-256 Encrypted</span>
                    <?php endif ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Quick actions & status summary -->
    <div class="card" style="display: flex; flex-direction: column; justify-content: space-between;">
        <div>
            <h3 class="card-title-lg" style="margin-bottom: 8px;">File Sync</h3>
            <p style="font-size: 13px; color: var(--text-secondary); line-height: 1.45; margin-bottom: 14px;">
                Send local reports and photos to the remote WebDAV server or verify file integrity.
            </p>

            <div style="display: flex; flex-direction: column; gap: 10px;">
                <form method="post" onsubmit="return confirm('All local files will be uploaded to the WebDAV server and their byte sizes verified. Start?');">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="manual_sync">
                    <button type="submit" class="btn btn-primary" style="width: 100%; justify-content: center; padding: 10px;">
                        🔄 Sync &amp; Verify Now
                    </button>
                </form>

                <form method="post">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="verify_only">
                    <button type="submit" class="btn btn-secondary" style="width: 100%; justify-content: center; padding: 9px;">
                        🔍 Check Files (Dry-Check)
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- ── FILE CHECK & SYNC VERIFICATION REPORT ── -->
<div class="card" style="margin-bottom: 24px;">
    <div class="card-header-flex">
        <div>
            <h3 class="card-title-lg">📊 File Check &amp; Integrity Verification Report</h3>
            <div style="font-size: 12px; color: var(--text-secondary); margin-top: 2px;">
                Presence of each file on the remote WebDAV server, HTTP response code and byte size check result
            </div>
        </div>
        <?php if ($syncReport): ?>
            <div style="text-align: right;">
                <span class="chip <?= $syncReport['success'] ? 'chip-green' : 'chip-yellow' ?>">
                    <?= $syncReport['action'] === 'upload_and_verify' ? '🔄 Upload &amp; Verification' : '🔍 Check Only (Dry-Check)' ?>
                </span>
                <div style="font-size: 11px; color: var(--text-tertiary); margin-top: 4px;">
                    Report date: <?= e($syncReport['timestamp'] ?? '') ?>
                </div>
            </div>
        <?php endif ?>
    </div>

    <?php if ($syncReport): ?>
        <!-- Summary KPI cards -->
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 12px; margin-bottom: 18px;">
            <div style="background: var(--surface-variant); padding: 14px; border-radius: var(--radius); text-align: center;">
                <div style="font-size: 11px; font-weight: 600; color: var(--text-secondary); text-transform: uppercase;">Total Files</div>
                <div style="font-size: 24px; font-weight: 700; margin-top: 4px;"><?= (int)($syncReport['total'] ?? 0) ?></div>
            </div>
            <div style="background: rgba(24, 128, 56, 0.1); border: 1px solid rgba(24, 128, 56, 0.3); padding: 14px; border-radius: var(--radius); text-align: center;">
                <div style="font-size: 11px; font-weight: 600; color: #188038; text-transform: uppercase;">✓ Verified Successfully</div>
                <div style="font-size: 24px; font-weight: 700; color: #188038; margin-top: 4px;"><?= (int)($syncReport['verified'] ?? 0) ?></div>
            </div>
            <div style="background: rgba(234, 134, 0, 0.1); border: 1px solid rgba(234, 134, 0, 0.3); padding: 14px; border-radius: var(--radius); text-align: center;">
                <div style="font-size: 11px; font-weight: 600; color: #ea8600; text-transform: uppercase;">⚠️ Size Mismatch</div>
                <div style="font-size: 24px; font-weight: 700; color: #ea8600; margin-top: 4px;"><?= (int)($syncReport['mismatch'] ?? 0) ?></div>
            </div>
            <div style="background: rgba(217, 48, 37, 0.1); border: 1px solid rgba(217, 48, 37, 0.3); padding: 14px; border-radius: var(--radius); text-align: center;">
                <div style="font-size: 11px; font-weight: 600; color: #d93025; text-transform: uppercase;">✕ Missing on Server / Error</div>
                <div style="font-size: 24px; font-weight: 700; color: #d93025; margin-top: 4px;"><?= (int)($syncReport['failed'] ?? 0) ?></div>
            </div>
        </div>

        <?php if (!empty($syncReport['items'])): ?>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Type</th>
                            <th>File Name &amp; Remote Location</th>
                            <th>Local Size</th>
                            <th>WebDAV Size</th>
                            <th>HTTP Code</th>
                            <th>Verification Status</th>
                            <th>Diagnosis / Message</th>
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
                                        <span class="chip chip-green chip-sm">✓ Verified (Size Matched)</span>
                                    <?php elseif ($item['status'] === 'size_mismatch'): ?>
                                        <span class="chip chip-yellow chip-sm">⚠️ Size Mismatch</span>
                                    <?php elseif ($item['status'] === 'not_found'): ?>
                                        <span class="chip chip-red chip-sm">✕ Not Found on Server</span>
                                    <?php else: ?>
                                        <span class="chip chip-red chip-sm">✕ Upload Error</span>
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
                No local files to scan were found.
            </div>
        <?php endif ?>
    <?php else: ?>
        <div style="text-align: center; padding: 36px 16px; color: var(--text-secondary);">
            <div style="font-size: 32px; margin-bottom: 8px;">🔍</div>
            <div style="font-size: 15px; font-weight: 600; color: var(--text-primary); margin-bottom: 4px;">
                No File Verification Report Has Been Run Yet
            </div>
            <div style="font-size: 13px; max-width: 520px; margin: 0 auto 16px;">
                Click the <strong>&quot;Sync &amp; Verify Now&quot;</strong> or <strong>&quot;Check Remote Server Files&quot;</strong> button above to fully verify your files on the WebDAV server and check their byte integrity.
            </div>
        </div>
    <?php endif ?>
</div>

<!-- ── GeneralLog.txt live console ── -->
<div class="card">
    <div class="card-header-flex">
        <h3 class="card-title-lg">📜 GeneralLog.txt (Main System &amp; WebDAV Log)</h3>
        <span style="font-size: 12px; color: var(--text-tertiary);">
            Local Path: <code>_private/storage/logs/GeneralLog.txt</code>
        </span>
    </div>

    <pre style="background: #1a1a24; color: #4ade80; padding: 16px; border-radius: var(--radius); font-family: 'Consolas', 'Courier New', monospace; font-size: 12px; line-height: 1.6; max-height: 420px; overflow-y: auto; white-space: pre-wrap; border: 1px solid #2d2d3d;"><?= e($generalLogContent) ?></pre>
</div>

<!-- ── Dialog: edit the WebDAV details ── -->
<div class="modal-backdrop" id="webdavSettingsModal">
    <div class="modal-box" style="max-width: 580px;">
        <div class="modal-header">
            <h3 class="modal-title">WebDAV Server Connection Settings</h3>
            <button class="modal-close-btn" type="button" id="closeSettingsModal">&times;</button>
        </div>
        <form method="post">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_webdav_settings">

            <div class="modal-body">
                <div class="form-group">
                    <label class="form-check" style="font-weight: 600; font-size: 15px;">
                        <input type="checkbox" name="webdav_enabled" value="1" <?= $currentEnabled ? 'checked' : '' ?>>
                        <span>Enable WebDAV Integration (Automatic Sync On)</span>
                    </label>
                </div>

                <div class="form-group">
                    <label class="form-label" for="webdav_url">WebDAV Login Link (URL) *</label>
                    <input 
                        type="url" 
                        class="form-control" 
                        id="webdav_url" 
                        name="webdav_url" 
                        placeholder="https://dav.yourserver.com/remote.php/webdav/" 
                        value="<?= e($currentUrl) ?>" 
                        required
                    >
                    <div style="font-size: 11px; color: var(--text-tertiary); margin-top: 2px;">
                        Nextcloud, ownCloud, cPanel WebDAV or custom WebDAV endpoint address.
                    </div>
                </div>

                <div class="form-row-2 form-row">
                    <div class="form-group">
                        <label class="form-label" for="webdav_username">WebDAV Username *</label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="webdav_username" 
                            name="webdav_username" 
                            placeholder="username" 
                            value="<?= e($currentUsername) ?>" 
                            required
                        >
                    </div>

                    <div class="form-group">
                        <label class="form-label" for="webdav_root_dir">Project folder</label>
                        <input 
                            type="text" 
                            class="form-control" 
                            id="webdav_root_dir" 
                            name="webdav_root_dir" 
                            placeholder="Project Backups/site-name" 
                            value="<?= e($currentRootDir) ?>"
                        >
                        <div style="font-size: 12px; color: var(--text-tertiary); margin-top: 4px;">Logs go to this folder's logs subfolder, nightly backups to its yedekler subfolder. &quot;logs&quot; keeps the old layout (logs at the root).</div>
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="webdav_password">
                        WebDAV Password
                        <?php if ($hasPassword): ?>
                            <span style="font-weight: normal; color: var(--text-tertiary);">(Leave blank to keep the current password)</span>
                        <?php else: ?>
                            <span style="font-weight: normal; color: var(--danger);">(Required)</span>
                        <?php endif ?>
                    </label>
                    <input 
                        type="password" 
                        class="form-control" 
                        id="webdav_password" 
                        name="webdav_password" 
                        placeholder="<?= $hasPassword ? 'Current password is kept (type to change it)' : 'Enter your WebDAV password' ?>" 
                        autocomplete="new-password"
                        <?= $hasPassword ? '' : 'required' ?>
                    >
                    <div style="font-size: 11px; color: var(--text-tertiary); margin-top: 2px;">
                        Your password is encrypted on the server with an AES-256 key and stored in the database.
                    </div>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" id="btnCancelSettings">Cancel</button>
                <button type="submit" class="btn btn-primary">Save &amp; Test Connection</button>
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
