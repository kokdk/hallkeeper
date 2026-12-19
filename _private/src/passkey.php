<?php
declare(strict_types=1);

// Passkey (WebAuthn) verification in plain PHP + openssl. Attestation is not verified ("none" is enough);
// signatures: ES256 (-7) and RS256 (-257). Pure functions (pk_verify_*) never touch the database; the tests call them.

final class PasskeyError extends RuntimeException {}

function b64u_enc(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }
function b64u_dec(string $s): string {
    $r = base64_decode(strtr($s, '-_', '+/'), true);
    if ($r === false) throw new PasskeyError('bad base64');
    return $r;
}

/** Minimal CBOR decoder: integer, byte/text string, array, map, true/false/null. */
function cbor_decode(string $s, int &$o = 0) {
    if ($o >= strlen($s)) throw new PasskeyError('cbor: eof');
    $b = ord($s[$o++]);
    $major = $b >> 5;
    $info = $b & 31;
    if ($major === 7) {
        return match ($info) { 20 => false, 21 => true, 22 => null, default => throw new PasskeyError('cbor: simple') };
    }
    if ($info < 24) $n = $info;
    elseif ($info <= 27) {
        $len = 1 << ($info - 24);
        if ($o + $len > strlen($s)) throw new PasskeyError('cbor: eof');
        $n = 0;
        for ($i = 0; $i < $len; $i++) $n = ($n << 8) | ord($s[$o + $i]);
        $o += $len;
        if ($n < 0) throw new PasskeyError('cbor: too big');
    } else throw new PasskeyError('cbor: indefinite');
    switch ($major) {
        case 0: return $n;
        case 1: return -1 - $n;
        case 2: case 3:
            if ($o + $n > strlen($s)) throw new PasskeyError('cbor: eof');
            $v = substr($s, $o, $n); $o += $n; return $v;
        case 4:
            $a = [];
            for ($i = 0; $i < $n; $i++) $a[] = cbor_decode($s, $o);
            return $a;
        case 5:
            $m = [];
            for ($i = 0; $i < $n; $i++) { $k = cbor_decode($s, $o); $m[$k] = cbor_decode($s, $o); }
            return $m;
    }
    throw new PasskeyError('cbor: tag');
}

function der_len(int $n): string {
    if ($n < 128) return chr($n);
    $b = ltrim(pack('N', $n), "\0");
    return chr(0x80 | strlen($b)) . $b;
}
function der(int $tag, string $v): string { return chr($tag) . der_len(strlen($v)) . $v; }
function der_uint(string $b): string {
    $b = ltrim($b, "\0");
    if ($b === '' || ord($b[0]) & 0x80) $b = "\0" . $b;
    return der(0x02, $b);
}

/** COSE key → PEM (ES256 P-256 or RS256). */
function cose_to_pem(array $k): string {
    $alg = $k[3] ?? null;
    if (($k[1] ?? null) === 2 && $alg === -7 && ($k[-1] ?? null) === 1
        && strlen((string)($k[-2] ?? '')) === 32 && strlen((string)($k[-3] ?? '')) === 32) {
        $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . "\x04" . $k[-2] . $k[-3];
    } elseif (($k[1] ?? null) === 3 && $alg === -257 && isset($k[-1], $k[-2]) && strlen($k[-1]) >= 256) {
        $rsa = der(0x30, der_uint($k[-1]) . der_uint($k[-2]));
        $der = der(0x30, hex2bin('300d06092a864886f70d0101010500') . der(0x03, "\0" . $rsa));
    } else {
        throw new PasskeyError('unsupported key');
    }
    $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
    if (!openssl_pkey_get_public($pem)) throw new PasskeyError('bad key');
    return $pem;
}

/** clientDataJSON: checks the type, the single-use challenge and the origin. */
function pk_check_client(string $cdj, string $type, string $challenge, string $rpId): void {
    $c = json_decode($cdj, true);
    if (!is_array($c) || ($c['type'] ?? '') !== $type) throw new PasskeyError('type');
    if (!hash_equals($challenge, (string)($c['challenge'] ?? ''))) throw new PasskeyError('challenge');
    if (!pk_origin_ok((string)($c['origin'] ?? ''), $rpId)) throw new PasskeyError('origin');
    if (!empty($c['crossOrigin'])) throw new PasskeyError('cross origin');
}

/** The origin must be the rpId itself or a subdomain (*.rpId) over https; http only in local tests. */
function pk_origin_ok(string $origin, string $rpId): bool {
    $u = parse_url($origin);
    $host = strtolower((string)($u['host'] ?? ''));
    $local = in_array($rpId, ['localhost', '127.0.0.1'], true);
    return ($u['scheme'] ?? '') === ($local ? 'http' : 'https') && !isset($u['path'])
        && ($host === $rpId || str_ends_with($host, '.' . $rpId));
}

/** authenticatorData: rpId hash, user presence (UP) and user verification (UV) are required. */
function pk_parse_auth(string $ad, string $rpId): array {
    if (strlen($ad) < 37) throw new PasskeyError('authData short');
    if (!hash_equals(hash('sha256', $rpId, true), substr($ad, 0, 32))) throw new PasskeyError('rpId');
    $flags = ord($ad[32]);
    if (!($flags & 0x01) || !($flags & 0x04)) throw new PasskeyError('user verification');
    $r = ['flags' => $flags, 'count' => unpack('N', substr($ad, 33, 4))[1]];
    if ($flags & 0x40) {
        if (strlen($ad) < 55) throw new PasskeyError('authData short');
        $len = unpack('n', substr($ad, 53, 2))[1];
        $r['cred_id'] = substr($ad, 55, $len);
        if ($len < 16 || strlen($r['cred_id']) !== $len) throw new PasskeyError('credential id');
        $o = 55 + $len;
        $key = cbor_decode($ad, $o);
        if (!is_array($key)) throw new PasskeyError('key');
        $r['pem'] = cose_to_pem($key);
    }
    return $r;
}

/** Registration: returns [id (raw), PEM, counter]. */
function pk_verify_registration(string $attObj, string $cdj, string $challenge, string $rpId): array {
    pk_check_client($cdj, 'webauthn.create', $challenge, $rpId);
    $o = 0;
    $att = cbor_decode($attObj, $o);
    if (!is_array($att) || !is_string($att['authData'] ?? null)) throw new PasskeyError('attestation');
    $a = pk_parse_auth($att['authData'], $rpId);
    if (!isset($a['cred_id'])) throw new PasskeyError('no credential');
    return [$a['cred_id'], $a['pem'], $a['count']];
}

/** Sign-in: checks the signature and counter; returns the new counter. */
function pk_verify_assertion(string $ad, string $cdj, string $sig, string $pem, int $stored,
                             string $challenge, string $rpId): int {
    pk_check_client($cdj, 'webauthn.get', $challenge, $rpId);
    $a = pk_parse_auth($ad, $rpId);
    if (openssl_verify($ad . hash('sha256', $cdj, true), $sig, $pem, OPENSSL_ALGO_SHA256) !== 1) {
        throw new PasskeyError('signature');
    }
    // Devices without a counter always send 0; on a device that has one, going backwards means a copied key
    if (($a['count'] !== 0 || $stored !== 0) && $a['count'] <= $stored) throw new PasskeyError('counter');
    return $a['count'];
}

// ── Server side (session + database) ──

/** rpId: 'passkey_rp_id' from the config (e.g. yourdomain.com; shared by the domain and all its subdomains) or the request's domain (without www.). */
function pk_rp_id(): string {
    $host = (string)preg_replace('/^www\./', '', strtolower(explode(':', $_SERVER['HTTP_HOST'] ?? '')[0]));
    $rp = strtolower((string)(cfg()['passkey_rp_id'] ?? ''));
    return ($rp !== '' && ($host === $rp || str_ends_with($host, '.' . $rp))) ? $rp : $host;
}

function pk_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

/** Passkeys work only over HTTPS and while the setting on the Permissions page is on (default on); otherwise they are shown nowhere. */
function pk_enabled(): bool {
    return pk_https() && get_setting('passkey_enabled', '1') === '1';
}

/** Creates the table if missing: at the first version approval the updater may not run the migration file. */
/** The user's passkey permission at sign-in (no session yet): always on for the owner, for others as ticked on the Permissions page (default on). */
function pk_user_allowed(array $u): bool {
    $owner = mb_strtolower(trim((string)(cfg()['room_manager'] ?? '')));
    if ($owner !== '' && $u['role'] === 'admin' && mb_strtolower((string)$u['username']) === $owner) return true;
    return user_perm_rows((int)$u['id'])['passkey.use'] ?? true;
}

function pk_table(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    db()->exec((string)file_get_contents(dirname(__DIR__, 2) . '/sql/migrate_v14_passkeys.sql'));
}

function pk_new_challenge(string $type): string {
    $c = b64u_enc(random_bytes(32));
    $_SESSION['pk_chal'] = ['c' => $c, 'type' => $type, 'exp' => time() + 300];
    return $c;
}

/** Uses the challenge once (valid for 5 minutes). */
function pk_take_challenge(string $type): string {
    $ch = $_SESSION['pk_chal'] ?? null;
    unset($_SESSION['pk_chal']);
    if (!is_array($ch) || $ch['type'] !== $type || $ch['exp'] < time()) throw new PasskeyError('challenge expired');
    return $ch['c'];
}

function pk_list(int $uid): array {
    pk_table();
    $st = db()->prepare('SELECT id, name, created_at, last_used_at FROM passkeys WHERE user_id=? ORDER BY id');
    $st->execute([$uid]);
    return $st->fetchAll();
}
