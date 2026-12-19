<?php
declare(strict_types=1);

/**
 * Phone notifications (Web Push) for new report requests.
 * The message carries no content: the phone only learns that something arrived and sw.js shows a fixed text,
 * so no name or hall goes through Apple, Google or Mozilla or shows on a lock screen.
 */
const PUSH_HOSTS = '/(^|\.)(push\.apple\.com|fcm\.googleapis\.com|push\.services\.mozilla\.com|notify\.windows\.com)$/';

/** Active users who can approve reports: they get the request notice and may turn phone notifications on. */
function report_approvers(): array {
    $users = db()->query('SELECT id, role FROM users WHERE active=1')->fetchAll();
    return array_map(fn($u) => (int)$u['id'], array_values(array_filter($users, fn($u) => user_can($u, 'reports', 'edit'))));
}

/** May the session user turn notifications on? (site switch on the Permissions page + permission to approve reports) */
function push_allowed(): bool {
    return isset($_SESSION['uid']) && get_setting('push_enabled', '1') === '1' && can('reports', 'edit');
}

function push_table(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    db()->exec((string)file_get_contents(dirname(__DIR__, 2) . '/sql/migrate_v26_2_push.sql'));
}

function push_b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }

/** The site's key pair, made on first use. Returns [private key PEM, public key as 65 raw bytes]. */
function push_keys(): array {
    $pem = decrypt_secret(get_setting('push_vapid_secret'));
    if ($pem === '') {
        $k = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if (!$k || !openssl_pkey_export($k, $new)) throw new RuntimeException('no EC key: ' . openssl_error_string());
        // Two first visits at once: the key that was saved first wins
        db()->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('push_vapid_secret', ?)")->execute([encrypt_secret($new)]);
        $pem = decrypt_secret(get_setting('push_vapid_secret'));
    }
    $ec = openssl_pkey_get_details(openssl_pkey_get_private($pem))['ec'];
    return [$pem, "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)];
}

/** Signed proof (RFC 8292) that the message comes from this site. */
function push_auth(string $endpoint): string {
    [$pem, $pub] = push_keys();
    $u = parse_url($endpoint);
    $host = preg_replace('/[^a-z0-9.-].*$/i', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $data = push_b64('{"typ":"JWT","alg":"ES256"}') . '.' . push_b64(json_encode(
        ['aud' => $u['scheme'] . '://' . $u['host'], 'exp' => time() + 43200, 'sub' => 'https://' . $host], JSON_UNESCAPED_SLASHES));
    openssl_sign($data, $der, $pem, OPENSSL_ALGO_SHA256);
    return 'vapid t=' . $data . '.' . push_b64(push_der_to_raw($der)) . ', k=' . push_b64($pub);
}

/** OpenSSL gives a DER signature, the token needs r and s as 32 bytes each. */
function push_der_to_raw(string $der): string {
    $raw = '';
    $at = 2;
    for ($i = 0; $i < 2; $i++) {
        $len = ord($der[$at + 1]);
        $raw .= str_pad(ltrim(substr($der, $at + 2, $len), "\0"), 32, "\0", STR_PAD_LEFT);
        $at += 2 + $len;
    }
    return $raw;
}

function push_endpoint_ok(string $url): bool {
    $u = parse_url($url);
    return strlen($url) <= 1000 && ($u['scheme'] ?? '') === 'https' && !isset($u['port']) && !isset($u['user'])
        && preg_match(PUSH_HOSTS, strtolower((string)($u['host'] ?? ''))) === 1;
}

/**
 * Wakes the phones of these users; a phone that is gone is forgotten. Returns how many messages were accepted.
 * A failure never stops the page. shortcut: sent inside the request (5 s at most), move to a background job if there are many phones.
 */
function push_send(array $userIds): int {
    if (!$userIds || get_setting('push_enabled', '1') !== '1') return 0;
    $sent = 0;
    try {
        push_table();
        $st = db()->prepare('SELECT id, endpoint FROM push_subscriptions WHERE user_id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ')');
        $st->execute(array_values($userIds));
        $mh = curl_multi_init();
        $all = [];
        foreach ($st->fetchAll() as $s) {
            if (!push_endpoint_ok($s['endpoint'])) continue;
            $c = curl_init($s['endpoint']);
            curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_HTTPHEADER => ['TTL: 86400', 'Urgency: high', 'Content-Length: 0', 'Authorization: ' . push_auth($s['endpoint'])]]);
            curl_multi_add_handle($mh, $c);
            $all[$s['id']] = $c;
        }
        do { curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh, 1); } while ($running);
        foreach ($all as $id => $c) {
            $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            if ($code >= 200 && $code < 300) $sent++;
            elseif ($code === 404 || $code === 410) db()->prepare('DELETE FROM push_subscriptions WHERE id=?')->execute([$id]);
            else error_log("push #$id: HTTP $code " . curl_error($c) . ' ' . substr((string)curl_multi_getcontent($c), 0, 200));
            curl_multi_remove_handle($mh, $c);
        }
    } catch (\Throwable $x) {
        error_log('push: ' . $x->getMessage());
    }
    return $sent;
}

/** Script tag with what push.js needs. */
function push_js_tag(): string {
    $f = dirname(__DIR__, 2) . '/push.js';
    return '<script src="push.js?v=' . (@filemtime($f) ?: 1) . '" defer data-csrf="' . csrf_token() . '" data-lang="' . lang() . '"></script>';
}
