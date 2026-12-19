<?php
declare(strict_types=1);

/**
 * The owner account: who it is, handing it over, and the two ways back in (recovery code, owner_recovery line in config.php).
 * The settings row owner_uid names the owner. Until it exists (installs from before 26.2) room_manager in config.php does.
 */
const OWNER_TRANSFER_DAYS = 7;

/** Id of the owner account. 0: no owner is set up, every admin manages halls. -1: one is named but that account does not exist. */
function owner_id(bool $fresh = false): int {
    static $id = null;
    if ($id !== null && !$fresh) return $id;
    // No get_setting() here: on a database error it would fall back to the previous owner
    $uid = (int)db()->query("SELECT setting_value FROM settings WHERE setting_key='owner_uid'")->fetchColumn();
    if ($uid > 0) return $id = $uid;
    $name = trim((string)(cfg()['room_manager'] ?? ''));
    if ($name === '') return $id = 0;
    $st = db()->prepare('SELECT id FROM users WHERE username=?');
    $st->execute([$name]);
    return $id = (int)$st->fetchColumn() ?: -1;
}

/** Is the session user the owner? The hidden owner pages open only for this account, and its permissions cannot be turned off. */
function is_room_owner(): bool {
    $id = owner_id();
    return $id > 0 && ($_SESSION['role'] ?? '') === 'admin' && (int)($_SESSION['uid'] ?? 0) === $id;
}

/** The name in config.php while no such account exists: whoever took it would become the owner. */
function owner_name_reserved(string $username): bool {
    return owner_id() === -1 && mb_strtolower(trim($username)) === mb_strtolower(trim((string)(cfg()['room_manager'] ?? '')));
}

/** Writes or deletes (null) a setting and lets a database error through, unlike set_setting(). */
function owner_set(string $key, ?string $value): void {
    if ($value === null) { db()->prepare('DELETE FROM settings WHERE setting_key=?')->execute([$key]); return; }
    db()->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=NOW()')->execute([$key, $value]);
}

/** Keeps the owner by id, so renaming the account does not lose the ownership. Call before a rename. */
function owner_pin(): void {
    if (owner_id() > 0) owner_set('owner_uid', (string)owner_id());
}

/** Runs $fn in a transaction that holds the owner lock, so a transfer, a recovery and a cancel never mix. */
function owner_locked(callable $fn) {
    $pdo = db();
    $pdo->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('owner_lock', '')")->execute();
    $pdo->beginTransaction();
    try {
        $pdo->query("SELECT setting_value FROM settings WHERE setting_key='owner_lock' FOR UPDATE")->fetch();
        owner_id(true);
        $r = $fn();
        $pdo->commit();
        return $r;
    } catch (\Throwable $x) {
        $pdo->rollBack();
        throw $x;
    } finally {
        owner_id(true);
    }
}

/** Asks for the session user's own password before a serious step; 5 wrong tries stop it for 15 minutes. */
function confirm_password(string $pass): bool {
    $uid = (int)$_SESSION['uid'];
    $eh = hash('sha256', 'confirm:' . $uid);
    $n = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE email_hash=? AND created_at > NOW() - INTERVAL 15 MINUTE');
    $n->execute([$eh]);
    if ((int)$n->fetchColumn() >= 5) return false;
    $st = db()->prepare('SELECT pass_hash FROM users WHERE id=? AND active=1');
    $st->execute([$uid]);
    if (password_verify($pass, (string)$st->fetchColumn())) return true;
    db()->prepare('INSERT INTO login_attempts (ip, email_hash) VALUES (?, ?)')->execute([inet_pton(client_ip()), $eh]);
    return false;
}

// ── Transfer ──

/** The transfer waiting for an answer: [from, to, at, to_name, from_name], or null. It ends by itself after OWNER_TRANSFER_DAYS. */
function owner_transfer(): ?array {
    $t = json_decode((string)db()->query("SELECT setting_value FROM settings WHERE setting_key='owner_transfer'")->fetchColumn(), true);
    if (!is_array($t) || (int)$t['from'] !== owner_id() || (int)$t['at'] < time() - OWNER_TRANSFER_DAYS * 86400) return null;
    $st = db()->prepare("SELECT id, username FROM users WHERE id IN (?, ?) AND role='admin' AND active=1");
    $st->execute([$t['from'], $t['to']]);
    $names = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!isset($names[$t['from']], $names[$t['to']])) return null;
    return $t + ['from_name' => $names[$t['from']], 'to_name' => $names[$t['to']]];
}

/** Offers the ownership to another active admin. Returns an error text, or '' when the offer is made. */
function owner_transfer_offer(int $to, string $typedName, string $pass): string {
    if (!is_room_owner()) not_found();
    if (owner_recovery_line() !== 0) return 'First remove the owner_recovery line from config.php.';
    $st = db()->prepare("SELECT username FROM users WHERE id=? AND id<>? AND role='admin' AND active=1");
    $st->execute([$to, owner_id()]);
    $name = $st->fetchColumn();
    if ($name === false) return 'Choose an active administrator.';
    if (mb_strtolower(trim($typedName)) !== mb_strtolower((string)$name)) return 'The username you typed does not match the chosen account.';
    if (!confirm_password($pass)) return 'Your current password is wrong, or too many attempts were made.';
    $from = owner_id();
    owner_locked(fn() => owner_set('owner_transfer', json_encode(['from' => $from, 'to' => $to, 'at' => time()])));
    add_notification($to, 'owner_transfer', null, 'You were offered the ownership of this panel.');
    audit('owner_transfer_offer', 'users', ['to' => $name]);
    return '';
}

function owner_transfer_cancel(): void {
    $t = owner_transfer();
    if (!$t || !in_array((int)$_SESSION['uid'], [(int)$t['from'], (int)$t['to']], true)) not_found();
    owner_locked(fn() => owner_set('owner_transfer', null));
    $byTarget = (int)$_SESSION['uid'] === (int)$t['to'];
    add_notification((int)$t[$byTarget ? 'from' : 'to'], 'owner_transfer', null, $byTarget ? 'The ownership offer was declined.' : 'The ownership offer was withdrawn.');
    audit($byTarget ? 'owner_transfer_decline' : 'owner_transfer_cancel', 'users', ['to' => $t['to_name']]);
}

/** The invited admin takes over. The previous owner stays an admin and the old recovery code stops working. */
function owner_transfer_accept(string $pass): string {
    $me = (int)$_SESSION['uid'];
    if ((int)(owner_transfer()['to'] ?? 0) !== $me) not_found();
    if (!confirm_password($pass)) return 'Your current password is wrong, or too many attempts were made.';
    $t = owner_locked(function () use ($me) {
        $t = owner_transfer(); // read again under the lock: it may just have been withdrawn
        if ((int)($t['to'] ?? 0) !== $me) return null;
        owner_set('owner_uid', (string)$me);
        owner_set('owner_transfer', null);
        owner_set('owner_recovery_hash', null);
        return $t;
    });
    if (!$t) return 'This offer is no longer valid.';
    add_notification((int)$t['from'], 'owner_transfer', null, 'The ownership of this panel was handed over.');
    audit('owner_transfer_accept', 'users', ['from' => $t['from_name'], 'to' => $t['to_name']]);
    return '';
}

// ── Recovery ──

/** Makes a new recovery code and returns it. Only its hash is stored; an older code stops working. */
function owner_recovery_new(): string {
    $abc = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'; // 32 characters without 0/O and 1/I: 5 bits each, 160 bits in all
    $code = '';
    foreach (str_split(random_bytes(32)) as $b) $code .= $abc[ord($b) & 31];
    owner_set('owner_recovery_hash', hash('sha256', $code));
    return implode('-', str_split($code, 4));
}

/** Id of the account named in config.php as owner_recovery (last resort with access to the hosting account); 0 without the line, -1 if unknown. */
function owner_recovery_line(): int {
    $name = trim((string)(cfg()['owner_recovery'] ?? ''));
    if ($name === '') return 0;
    $st = db()->prepare('SELECT id FROM users WHERE username=?');
    $st->execute([$name]);
    return (int)$st->fetchColumn() ?: -1;
}

/** While the line is in config.php, that account is the owner, active and an admin. Runs on the sign-in and recovery pages. */
function owner_recovery_apply(): void {
    $uid = owner_recovery_line();
    if ($uid < 1) return;
    $st = db()->prepare("SELECT 1 FROM users WHERE id=? AND role='admin' AND active=1");
    $st->execute([$uid]);
    if (owner_id() === $uid && $st->fetchColumn()) return;
    owner_locked(fn() => owner_take($uid));
    audit('owner_recovered', 'users', ['uid' => $uid, 'method' => 'config.php']);
}

/** Inside owner_locked(): makes the account the owner, whatever state it was left in. */
function owner_take(int $uid): void {
    db()->prepare("UPDATE users SET role='admin', active=1 WHERE id=?")->execute([$uid]);
    owner_set('owner_uid', (string)$uid);
    owner_set('owner_transfer', null);
    owner_set('owner_recovery_hash', null);
}

/** Is there a way to recover right now? Otherwise recover.php is a plain 404. */
function owner_recovery_on(): bool {
    return owner_id() > 0 && (owner_recovery_line() > 0 || (string)get_setting('owner_recovery_hash', '') !== '');
}

/**
 * Sets a new password for the owner and signs in. $code: the recovery code or, while the owner_recovery line is in config.php,
 * the setup_key from the same file. Returns [error, new recovery code].
 */
function owner_recover(string $code, string $newPass): array {
    $ip = inet_pton(client_ip());
    $n = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=? AND created_at > NOW() - INTERVAL 15 MINUTE');
    $n->execute([$ip]);
    if ((int)$n->fetchColumn() >= 5) return ['Too many attempts. Try again in 15 minutes.', ''];

    $key = (string)(cfg()['setup_key'] ?? '');
    $byKey = owner_recovery_line() > 0 && strlen($key) >= 32 && $key !== 'A_RANDOM_VALUE_OF_AT_LEAST_32_CHARACTERS' && hash_equals($key, trim($code));
    $hash = hash('sha256', preg_replace('/[^0-9A-Z]/', '', strtoupper($code)));
    $row = owner_locked(function () use ($byKey, $hash, $newPass) {
        $uid = owner_id();
        // Read under the lock: the same code never works twice
        $saved = (string)db()->query("SELECT setting_value FROM settings WHERE setting_key='owner_recovery_hash'")->fetchColumn();
        if ($uid < 1 || (!$byKey && ($saved === '' || !hash_equals($saved, $hash)))) return null;
        owner_take($uid);
        db()->prepare('UPDATE users SET pass_hash=? WHERE id=?')->execute([password_hash($newPass, PASSWORD_DEFAULT), $uid]);
        $new = owner_recovery_new();
        $st = db()->prepare('SELECT id, username, email, phone, role FROM users WHERE id=?');
        $st->execute([$uid]);
        return ['u' => $st->fetch(), 'code' => $new];
    });
    if (!$row) {
        db()->prepare('INSERT INTO login_attempts (ip, email_hash) VALUES (?, ?)')->execute([$ip, hash('sha256', 'owner-recovery')]);
        audit('owner_recover_fail', 'users');
        return ['The recovery code is wrong.', ''];
    }
    login_session($row['u'], 'recovery');
    audit('owner_recovered', 'users', ['uid' => $row['u']['id'], 'method' => $byKey ? 'setup_key' : 'code']);
    return ['', $row['code']];
}
