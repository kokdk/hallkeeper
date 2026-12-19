<?php
declare(strict_types=1);
// Passkey endpoint (JSON). Registration only for a signed-in user; sign-in for everyone, rate limited.

require __DIR__ . '/_private/src/bootstrap.php';
require __DIR__ . '/_private/src/passkey.php';

secure_start();
if (!pk_enabled()) not_found();
header('Content-Type: application/json; charset=utf-8');

function out(array $d, int $code = 200): never {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_check(false)) out(['error' => t('Your session expired. Refresh the page and try again.')], 403);
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$step = (string)($_GET['step'] ?? '');
$uid = (int)($_SESSION['uid'] ?? 0);

try {
    pk_table();
    switch ($step) {
        case 'reg_options':
            if (!$uid || !can('passkey', 'use')) out(['error' => 'login'], 403);
            $u = current_user();
            $ex = db()->prepare('SELECT cred_id FROM passkeys WHERE user_id=?');
            $ex->execute([$uid]);
            out([
                'challenge' => pk_new_challenge('create'),
                'rp' => ['name' => 'HallKeeper', 'id' => pk_rp_id()],
                'user' => ['id' => b64u_enc((string)$uid), 'name' => $u['username'], 'displayName' => $u['username']],
                'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
                'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
                'attestation' => 'none',
                'excludeCredentials' => array_map(fn($c) => ['type' => 'public-key', 'id' => b64u_enc($c)], $ex->fetchAll(PDO::FETCH_COLUMN)),
                'timeout' => 120000,
            ]);

        case 'reg_finish':
            if (!$uid || !can('passkey', 'use')) out(['error' => 'login'], 403);
            $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 60)) ?: 'Passkey';
            [$cid, $pem, $count] = pk_verify_registration(b64u_dec((string)($in['attestationObject'] ?? '')),
                b64u_dec((string)($in['clientDataJSON'] ?? '')), pk_take_challenge('create'), pk_rp_id());
            db()->prepare('INSERT INTO passkeys (user_id, cred_id, public_key, sign_count, name) VALUES (?, ?, ?, ?, ?)')
                ->execute([$uid, $cid, $pem, $count, $name]);
            audit('passkey_add', 'users', ['uid' => $uid, 'name' => $name]);
            out(['ok' => true]);

        case 'login_options':
            out(['challenge' => pk_new_challenge('get'), 'rpId' => pk_rp_id(), 'userVerification' => 'required', 'timeout' => 120000]);

        case 'login_finish':
            $ip = inet_pton(client_ip());
            $eh = hash('sha256', 'passkey');
            $n = db()->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=? AND created_at > NOW() - INTERVAL 15 MINUTE');
            $n->execute([$ip]);
            if ((int)$n->fetchColumn() >= 5) {
                audit('login_blocked', null, ['method' => 'passkey']);
                out(['error' => t('Too many attempts. Please try again in 15 minutes.')], 429);
            }
            try {
                $chal = pk_take_challenge('get');
                $cid = b64u_dec((string)($in['id'] ?? ''));
                $st = db()->prepare('SELECT p.id pid, p.public_key, p.sign_count, u.id, u.username, u.email, u.phone, u.role
                                     FROM passkeys p JOIN users u ON u.id = p.user_id WHERE p.cred_id=? AND u.active=1');
                $st->execute([$cid]);
                $row = $st->fetch();
                if (!$row) throw new PasskeyError('unknown credential');
                if (!pk_user_allowed($row)) throw new PasskeyError('passkey off for user');
                $uh = (string)($in['userHandle'] ?? '');
                if ($uh !== '' && b64u_dec($uh) !== (string)$row['id']) throw new PasskeyError('user handle');
                $count = pk_verify_assertion(b64u_dec((string)($in['authenticatorData'] ?? '')), b64u_dec((string)($in['clientDataJSON'] ?? '')),
                    b64u_dec((string)($in['signature'] ?? '')), $row['public_key'], (int)$row['sign_count'], $chal, pk_rp_id());
            } catch (PasskeyError $e) {
                db()->prepare('INSERT INTO login_attempts (ip, email_hash) VALUES (?, ?)')->execute([$ip, $eh]);
                audit('login_fail', null, ['method' => 'passkey', 'reason' => $e->getMessage()]);
                out(['error' => t('The passkey could not be verified. It may not be registered on this site.')], 400);
            }
            db()->prepare('UPDATE passkeys SET sign_count=?, last_used_at=NOW() WHERE id=?')->execute([$count, $row['pid']]);
            login_session($row, 'passkey');
            out(['ok' => true]);
    }
    out(['error' => 'step'], 404);
} catch (PasskeyError $e) {
    audit('passkey_error', null, ['step' => $step, 'reason' => $e->getMessage()]);
    out(['error' => t('The passkey could not be verified. Please try again.')], 400);
} catch (Throwable $e) {
    error_log('passkey: ' . $e->getMessage());
    out(['error' => t('Something went wrong. Please try again.')], 500);
}
