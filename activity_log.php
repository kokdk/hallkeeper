<?php
declare(strict_types=1);

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/ui.php';

secure_start();
// Plain 404 for anyone without permission, visitors included (a redirect to the sign-in page would reveal that the page exists)
require_can('audit', 'view');

// Turkish labels of the actions
const ACTION_NAMES = [
    'login_ok'         => '✅ Successful Sign-in',
    'login_fail'       => '❌ Failed Sign-in Attempt',
    'login_blocked'    => '⛔ Sign-in Blocked (Rate Limit)',
    'logout'           => '🚪 Signed Out',
    'schedule_add'     => '➕ Program / Class Added',
    'schedule_edit'    => '✏️ Program Updated',
    'schedule_delete'  => '🗑️ Program Deleted',
    'user_add'         => '👤 New User Added',
    'user_edit'        => '🛠️ User Edited',
    'user_delete'      => '🚫 User Deleted',
    'password_changed' => '🔑 Password Changed',
    'report_request'   => '📑 Report Requested',
    'report_approved'  => '✓ Report Approved & Encrypted',
    'report_direct'    => '✓ Report Made Without Approval',
    'report_rejected'  => '✕ Report Rejected',
    'owner_transfer_offer'   => '👑 Ownership Offered',
    'owner_transfer_cancel'  => '👑 Ownership Offer Withdrawn',
    'owner_transfer_decline' => '👑 Ownership Offer Declined',
    'owner_transfer_accept'  => '👑 Ownership Handed Over',
    'owner_recovery_new'     => '🛟 Recovery Code Created',
    'owner_recovered'        => '🛟 Owner Account Recovered',
    'owner_recover_fail'     => '❌ Wrong Recovery Code',
    'report_download'  => '📥 Report Downloaded',
    'weekly_report_upload'  => '🗓️ Weekly Report Uploaded',
    'weekly_report_replace' => '🗓️ Weekly Report Updated',
    'weekly_report_delete'  => '🗑️ Weekly Report Deleted',
];

// Filtreler
$filterUser   = !empty($_GET['user_id']) ? (int)$_GET['user_id'] : 0;
$filterAction = !empty($_GET['action_type']) ? trim((string)$_GET['action_type']) : '';
$page         = max(1, (int)($_GET['p'] ?? 1));
$limit        = 50;
$offset       = ($page - 1) * $limit;

// User list (for the filter)
$allUsers = db()->query("SELECT id, username, email FROM users ORDER BY username ASC")->fetchAll();

$where = "WHERE 1=1";
$params = [];
if ($filterUser > 0) {
    $where .= " AND a.user_id = ?";
    $params[] = $filterUser;
}
if ($filterAction !== '') {
    $where .= " AND a.action = ?";
    $params[] = $filterAction;
}

// Total records
$countSt = db()->prepare("SELECT COUNT(*) FROM audit_log a $where");
$countSt->execute($params);
$totalRecords = (int)$countSt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRecords / $limit));

// Fetch the records
$sql = "SELECT a.*, u.username, u.email FROM audit_log a LEFT JOIN users u ON u.id = a.user_id $where ORDER BY a.id DESC LIMIT ? OFFSET ?";
$st = db()->prepare($sql);
foreach ($params as $idx => $val) {
    $st->bindValue($idx + 1, $val);
}
$st->bindValue(count($params) + 1, $limit, PDO::PARAM_INT);
$st->bindValue(count($params) + 2, $offset, PDO::PARAM_INT);
$st->execute();
$logs = $st->fetchAll();

page_head('Audit Log', 'activity');
?>

<div class="page-heading">
    <div>
        <h1 class="page-title">Audit Log</h1>
        <div class="page-subtitle">System access and security records</div>
    </div>
</div>

<!-- Filtre Kutusu -->
<div class="card" style="padding: 16px;">
    <form method="get" style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
        <div style="flex: 1; min-width: 200px;">
            <select class="form-select" name="user_id" onchange="this.form.submit()">
                <option value="0">All Users</option>
                <?php foreach ($allUsers as $u): ?>
                    <option value="<?= (int)$u['id'] ?>" <?= ($filterUser === (int)$u['id']) ? 'selected' : '' ?>>
                        <?= e($u['username']) ?> (<?= e($u['email']) ?>)
                    </option>
                <?php endforeach ?>
            </select>
        </div>

        <div style="width: 240px;">
            <select class="form-select" name="action_type" onchange="this.form.submit()">
                <option value="">All Action Types</option>
                <?php foreach (ACTION_NAMES as $actKey => $actName): ?>
                    <option value="<?= e($actKey) ?>" <?= ($filterAction === $actKey) ? 'selected' : '' ?>>
                        <?= e(t($actName)) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </div>

        <?php if ($filterUser > 0 || $filterAction !== ''): ?>
            <a class="btn btn-secondary" href="activity_log.php">Reset Filter</a>
        <?php endif ?>

        <div style="margin-left: auto; font-size: 13px; color: var(--text-secondary);">
            Total <strong><?= $totalRecords ?></strong> records found
        </div>
    </form>
</div>

<!-- Log table -->
<div class="card" style="padding: 0; overflow: hidden;">
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Date and time</th>
                    <th>User</th>
                    <th>Action</th>
                    <th>IP Address</th>
                    <th>Device &amp; Model</th>
                    <th>Operating System</th>
                    <th>Browser</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr>
                        <td colspan="8" style="text-align: center; padding: 36px; color: var(--text-secondary);">
                            Record not found.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($logs as $row): 
                        $ipStr = $row['ip'] ? inet_ntop($row['ip']) : 'Unknown';
                        $parsedUa = parse_user_agent($row['user_agent']);
                        $actName = ACTION_NAMES[$row['action']] ?? $row['action'];
                        $detailArr = !empty($row['detail']) ? json_decode($row['detail'], true) : [];
                    ?>
                        <tr>
                            <td style="white-space: nowrap; font-size: 13px;">
                                <strong><?= date('d.m.Y', strtotime($row['created_at'])) ?></strong><br>
                                <span style="color: var(--text-secondary);"><?= date('H:i:s', strtotime($row['created_at'])) ?></span>
                            </td>
                            <td>
                                <?php if (!empty($row['username'])): ?>
                                    <strong><?= e($row['username']) ?></strong>
                                <?php else: ?>
                                    <span style="color: var(--text-tertiary); font-style: italic;">Misafir / Anonim</span>
                                <?php endif ?>
                            </td>
                            <td style="white-space: nowrap;">
                                <span style="font-weight: 500;"><?= e(t($actName)) ?></span>
                            </td>
                            <td>
                                <code style="font-size: 12px; background: var(--surface-variant); padding: 2px 6px; border-radius: 4px;">
                                    <?= e($ipStr) ?>
                                </code>
                            </td>
                            <td>
                                <?php if ($parsedUa['device_type'] === 'Phone'): ?>
                                    <span class="chip chip-blue chip-sm">📱 Phone</span>
                                <?php elseif ($parsedUa['device_type'] === 'Tablet'): ?>
                                    <span class="chip chip-yellow chip-sm">📟 Tablet</span>
                                <?php else: ?>
                                    <span class="chip chip-grey chip-sm">💻 Desktop</span>
                                <?php endif ?>
                                <?php if (!empty($parsedUa['model'])): ?>
                                    <div style="font-size: 11px; font-weight: 600; color: var(--text-primary); margin-top: 2px;">
                                        <?= e($parsedUa['model']) ?>
                                    </div>
                                <?php endif ?>
                            </td>
                            <td>
                                <span style="font-size: 13px; font-weight: 500;"><?= e(t($parsedUa['os'])) ?></span>
                            </td>
                            <td>
                                <span style="font-size: 13px; color: var(--text-secondary);"><?= e(t($parsedUa['browser'])) ?></span>
                            </td>
                            <td style="font-size: 12px; max-width: 250px;">
                                <?php if (!empty($detailArr)): ?>
                                    <div style="background: var(--surface-variant); padding: 4px 8px; border-radius: 4px; overflow-x: auto;">
                                        <?php foreach ($detailArr as $k => $v): ?>
                                            <div><strong><?= e((string)$k) ?>:</strong> <?= is_scalar($v) ? e((string)$v) : e((string)json_encode($v, JSON_UNESCAPED_UNICODE)) ?></div>
                                        <?php endforeach ?>
                                    </div>
                                <?php elseif (!empty($row['target'])): ?>
                                    <span style="color: var(--text-secondary);"><?= e($row['target']) ?></span>
                                <?php else: ?>
                                    <span style="color: var(--text-tertiary);">-</span>
                                <?php endif ?>
                            </td>
                        </tr>
                    <?php endforeach ?>
                <?php endif ?>
            </tbody>
        </table>
    </div>

    <!-- Sayfalama -->
    <?php if ($totalPages > 1): ?>
        <div style="display: flex; justify-content: center; align-items: center; gap: 8px; padding: 16px; border-top: 1px solid var(--border);">
            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                <a 
                    class="btn btn-sm <?= ($i === $page) ? 'btn-primary' : 'btn-secondary' ?>" 
                    href="activity_log.php?p=<?= $i ?>&amp;user_id=<?= $filterUser ?>&amp;action_type=<?= urlencode($filterAction) ?>"
                >
                    <?= $i ?>
                </a>
            <?php endfor ?>
        </div>
    <?php endif ?>
</div>

<?php page_foot(); ?>
