<?php
declare(strict_types=1);

/**
 * Lightweight, standards-compliant WebDAV client with no dependencies.
 * Built on PHP 8.1 and cURL.
 * Reads its settings from the database (settings table, AES-256 encrypted).
 */
class WebDavClient
{
    private string $baseUrl;
    private string $username;
    private string $password;
    private bool $enabled;
    private string $rootDir;

    public function __construct(?array $config = null)
    {
        if ($config !== null) {
            $this->enabled  = !empty($config['enabled']);
            $this->baseUrl  = rtrim((string)($config['base_url'] ?? ''), '/') . '/';
            $this->username = (string)($config['username'] ?? '');
            $this->password = (string)($config['password'] ?? '');
            $this->rootDir  = trim((string)($config['root_dir'] ?? 'logs'), '/');
            return;
        }

        // 1. First read the settings from the database
        $dbEnabled  = get_setting('webdav_enabled');
        $dbUrl      = get_setting('webdav_url');
        $dbUser     = get_setting('webdav_username');
        $dbEncPass  = get_setting('webdav_password');
        $dbRootDir  = get_setting('webdav_root_dir');

        if ($dbUrl !== null) {
            $this->enabled  = ($dbEnabled === '1');
            $this->baseUrl  = rtrim($dbUrl, '/') . '/';
            $this->username = $dbUser ?? '';
            $this->password = decrypt_secret($dbEncPass);
            $this->rootDir  = trim($dbRootDir ?? 'logs', '/');
        } else {
            // 2. Fall back to config.php
            $c = cfg()['webdav'] ?? [];
            $this->enabled  = !empty($c['enabled']);
            $this->baseUrl  = rtrim((string)($c['base_url'] ?? ''), '/') . '/';
            $this->username = (string)($c['username'] ?? '');
            $this->password = (string)($c['password'] ?? '');
            $this->rootDir  = trim((string)($c['root_dir'] ?? 'logs'), '/');
        }
    }

    public function isEnabled(): bool
    {
        return $this->enabled && !empty($this->baseUrl);
    }

    public function getBaseUrl(): string {
        return $this->baseUrl;
    }

    public function getUsername(): string {
        return $this->username;
    }

    public function getRootDir(): string {
        return $this->rootDir;
    }

    /**
     * Project folder every remote path is placed under, e.g. "Project Backups/site": logs go to its logs/,
     * backups to its yedekler/. The old default "logs" (or empty) keeps the old layout at the WebDAV root.
     */
    public function projectDir(): string {
        if ($this->rootDir === '' || $this->rootDir === 'logs') return '';
        return implode('/', array_filter(explode('/', $this->rootDir), fn($s) => !in_array(trim($s), ['', '.', '..'], true)));
    }

    /** Full URL of a path relative to the project folder, each segment encoded (names may hold spaces). */
    private function url(string $rel): string {
        $p = trim(trim($this->projectDir() . '/' . ltrim($rel, '/'), '/'));
        return $this->baseUrl . ($p === '' ? '' : implode('/', array_map('rawurlencode', explode('/', $p))));
    }

    /**
     * Tests the connection and authorisation and saves the status to the database
     */
    public function testConnection(): array
    {
        if (empty($this->baseUrl)) {
            $res = [
                'success' => false,
                'status'  => 'not_configured',
                'message' => 'The WebDAV address (URL) is not set yet.',
                'code'    => 0
            ];
            $this->saveTestStatus($res);
            return $res;
        }

        $ch = $this->createCurl($this->baseUrl, 'PROPFIND');
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Depth: 0',
            'Content-Type: application/xml; charset="utf-8"'
        ]);
        
        $response = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        // Success (207 Multi-Status or 200 OK)
        if ($code === 207 || ($code >= 200 && $code < 300)) {
            $res = [
                'success' => true,
                'status'  => 'connected',
                'message' => 'Connection Successful! The WebDAV server was reached and the storage is active (HTTP ' . $code . ').',
                'code'    => $code
            ];
            $this->saveTestStatus($res);
            return $res;
        }

        // Authorisation error (wrong username or password)
        if ($code === 401 || $code === 403) {
            $res = [
                'success' => false,
                'status'  => 'auth_failed',
                'message' => 'Authorization Error: wrong WebDAV password or username (HTTP ' . $code . ').',
                'code'    => $code
            ];
            $this->saveTestStatus($res);
            return $res;
        }

        // Not found
        if ($code === 404) {
            $res = [
                'success' => false,
                'status'  => 'not_found',
                'message' => 'The WebDAV URL was not found (HTTP 404). Please check the server path.',
                'code'    => $code
            ];
            $this->saveTestStatus($res);
            return $res;
        }

        // General connection error
        $res = [
            'success' => false,
            'status'  => 'connection_failed',
            'message' => 'Connection Error: Could not reach the WebDAV server. ' . ($error ?: 'HTTP ' . $code),
            'code'    => $code
        ];
        $this->saveTestStatus($res);
        return $res;
    }

    private function saveTestStatus(array $res): void {
        set_setting('webdav_last_test_status', $res['status']);
        set_setting('webdav_last_test_message', $res['message']);
        set_setting('webdav_last_test_at', date('Y-m-d H:i:s'));
    }

    /**
     * Creates the remote folder hierarchy (MKCOL)
     */
    public function ensureDirectory(string $path): bool
    {
        if (!$this->isEnabled()) return false;

        $path = trim(trim($this->projectDir() . '/' . trim($path, '/'), '/'));
        if ($path === '') return true;

        $current = '';
        foreach (explode('/', $path) as $seg) {
            if ($seg === '') continue;
            $current .= rawurlencode($seg) . '/';
            $url = $this->baseUrl . $current;

            $ch = $this->createCurl($url, 'MKCOL');
            $response = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        }

        return true;
    }

    /**
     * Uploads a local file to the WebDAV server (PUT)
     */
    public function uploadFile(string $localFilePath, string $remoteRelativePath): bool
    {
        if (!$this->isEnabled() || !file_exists($localFilePath)) return false;

        $remoteDir = dirname($remoteRelativePath);
        if ($remoteDir !== '.' && $remoteDir !== '/' && $remoteDir !== '') {
            $this->ensureDirectory($remoteDir);
        }

        $url = $this->url($remoteRelativePath);
        $fp = fopen($localFilePath, 'r');
        if (!$fp) return false;

        $ch = $this->createCurl($url, 'PUT');
        curl_setopt($ch, CURLOPT_TIMEOUT, 900); // backups can be several MB on a slow link; 30 s is for small requests
        curl_setopt($ch, CURLOPT_PUT, true);
        curl_setopt($ch, CURLOPT_INFILE, $fp);
        curl_setopt($ch, CURLOPT_INFILESIZE, filesize($localFilePath));

        $response = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        fclose($fp);

        return ($code === 201 || $code === 204 || $code === 200);
    }

    /**
     * Uploads text or binary data straight to the WebDAV server (PUT)
     */
    public function uploadString(string $content, string $remoteRelativePath): bool
    {
        if (!$this->isEnabled()) return false;

        $remoteDir = dirname($remoteRelativePath);
        if ($remoteDir !== '.' && $remoteDir !== '/' && $remoteDir !== '') {
            $this->ensureDirectory($remoteDir);
        }

        $url = $this->url($remoteRelativePath);

        $ch = $this->createCurl($url, 'PUT');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $content);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/octet-stream',
            'Content-Length: ' . strlen($content)
        ]);

        $response = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ($code === 201 || $code === 204 || $code === 200);
    }

    /**
     * Checks whether a remote file exists on the WebDAV server and its size (HEAD / PROPFIND)
     * @return array{exists: bool, http_code: int, remote_size: ?int, error: ?string}
     */
    public function checkRemoteFile(string $remoteRelativePath): array
    {
        if (!$this->isEnabled()) {
            return ['exists' => false, 'http_code' => 0, 'remote_size' => null, 'error' => 'WebDAV is not active'];
        }

        $url = $this->url($remoteRelativePath);

        // 1. Try a HEAD request first (fast and light)
        $ch = $this->createCurl($url, 'HEAD');
        curl_setopt($ch, CURLOPT_NOBODY, true);
        curl_setopt($ch, CURLOPT_HEADER, true);
        $headRes = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentLength = (int)curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
        $error = curl_error($ch);
        curl_close($ch);

        if ($httpCode === 200 || $httpCode === 204) {
            return [
                'exists'      => true,
                'http_code'   => $httpCode,
                'remote_size' => $contentLength >= 0 ? $contentLength : null,
                'error'       => null
            ];
        }

        // 2. If HEAD is not supported or returns 405 (Method Not Allowed), ask with WebDAV PROPFIND
        if ($httpCode === 405 || $httpCode === 0 || $httpCode === 400) {
            $ch = $this->createCurl($url, 'PROPFIND');
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Depth: 0',
                'Content-Type: application/xml; charset="utf-8"'
            ]);
            $body = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($httpCode === 207 || $httpCode === 200) {
                $size = null;
                if (is_string($body) && preg_match('/<[a-zA-Z0-9:]*getcontentlength[^>]*>(\d+)<\/[a-zA-Z0-9:]*getcontentlength>/i', $body, $matches)) {
                    $size = (int)$matches[1];
                }
                return [
                    'exists'      => true,
                    'http_code'   => $httpCode,
                    'remote_size' => $size,
                    'error'       => null
                ];
            }
        }

        return [
            'exists'      => false,
            'http_code'   => $httpCode,
            'remote_size' => null,
            'error'       => $error ?: ($httpCode > 0 ? "HTTP {$httpCode}" : 'Could not connect')
        ];
    }

    /**
     * Verifies a local file against the one on the remote WebDAV server, down to the size in bytes
     * @return array{verified: bool, status: string, message: string, local_size: int, remote_size: ?int, http_code: int}
     */
    public function verifyFile(string $localFilePath, string $remoteRelativePath): array
    {
        if (!file_exists($localFilePath)) {
            return [
                'verified'    => false,
                'status'      => 'local_missing',
                'message'     => 'The local file was not found on disk.',
                'local_size'  => 0,
                'remote_size' => null,
                'http_code'   => 0
            ];
        }

        $localSize = filesize($localFilePath);
        $check = $this->checkRemoteFile($remoteRelativePath);

        if (!$check['exists']) {
            return [
                'verified'    => false,
                'status'      => 'not_found',
                'message'     => 'The file was not found on the remote WebDAV server (HTTP ' . $check['http_code'] . ').',
                'local_size'  => $localSize,
                'remote_size' => null,
                'http_code'   => $check['http_code']
            ];
        }

        // Compare if the remote file size is known
        if ($check['remote_size'] !== null && $check['remote_size'] !== $localSize) {
            return [
                'verified'    => false,
                'status'      => 'size_mismatch',
                'message'     => "Size mismatch detected (Local: {$localSize} B, Remote: {$check['remote_size']} B).",
                'local_size'  => $localSize,
                'remote_size' => $check['remote_size'],
                'http_code'   => $check['http_code']
            ];
        }

        return [
            'verified'    => true,
            'status'      => 'verified',
            'message'     => 'The file exists on the remote server and its size matches exactly (' . number_format($localSize) . ' bytes).',
            'local_size'  => $localSize,
            'remote_size' => $check['remote_size'] ?? $localSize,
            'http_code'   => $check['http_code']
        ];
    }

    /**
     * Uploads the file and verifies it on the server right away
     * @return array{success: bool, verified: bool, status: string, message: string, local_size: int, remote_size: ?int, http_code: int}
     */
    public function uploadAndVerify(string $localFilePath, string $remoteRelativePath): array
    {
        $uploaded = $this->uploadFile($localFilePath, $remoteRelativePath);
        if (!$uploaded) {
            $localSize = file_exists($localFilePath) ? filesize($localFilePath) : 0;
            return [
                'success'     => false,
                'verified'    => false,
                'status'      => 'upload_failed',
                'message'     => 'Upload (PUT) to the WebDAV server failed.',
                'local_size'  => $localSize,
                'remote_size' => null,
                'http_code'   => 0
            ];
        }

        $verify = $this->verifyFile($localFilePath, $remoteRelativePath);
        return [
            'success'     => $verify['verified'],
            'verified'    => $verify['verified'],
            'status'      => $verify['status'],
            'message'     => $verify['message'],
            'local_size'  => $verify['local_size'],
            'remote_size' => $verify['remote_size'],
            'http_code'   => $verify['http_code']
        ];
    }

    /**
     * Lists one folder (relative to the project folder) with PROPFIND Depth 1.
     * Returns [name => ['dir' => bool, 'size' => int]] sorted by name, or null on error.
     */
    public function listDir(string $rel): ?array
    {
        if (!$this->isEnabled()) return null;
        $ch = $this->createCurl(rtrim($this->url($rel), '/') . '/', 'PROPFIND');
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Depth: 1', 'Content-Type: application/xml; charset="utf-8"']);
        curl_setopt($ch, CURLOPT_POSTFIELDS, '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/><d:getcontentlength/></d:prop></d:propfind>');
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code !== 207 || !is_string($body)) return null;
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, 'SimpleXMLElement', LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if ($xml === false) return null;
        $xml->registerXPathNamespace('d', 'DAV:');
        $self = rtrim((string)parse_url(rtrim($this->url($rel), '/') . '/', PHP_URL_PATH), '/');
        $out = [];
        foreach ($xml->xpath('//d:response') as $r) {
            $r->registerXPathNamespace('d', 'DAV:');
            $path = rtrim(rawurldecode((string)parse_url((string)($r->xpath('d:href')[0] ?? ''), PHP_URL_PATH)), '/');
            if ($path === '' || $path === rawurldecode($self)) continue;
            $name = basename($path);
            $out[$name] = ['dir' => (bool)$r->xpath('.//d:resourcetype/d:collection'),
                           'size' => (int)($r->xpath('.//d:getcontentlength')[0] ?? 0)];
        }
        ksort($out, SORT_NATURAL);
        return $out;
    }

    /** Streams one remote file (relative to the project folder) to the output. Returns true on HTTP 200. */
    /** Streams a remote file to the browser. Only a 200 body is sent; $onStart runs once before the first byte (headers). */
    public function streamFile(string $rel, ?callable $onStart = null): bool
    {
        if (!$this->isEnabled()) return false;
        $ok = false;
        $started = false;
        $ch = $this->createCurl($this->url($rel), 'GET');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 900);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($c, $h) use (&$ok) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $h, $m)) $ok = $m[1] === '200'; // last status wins (redirects)
            return strlen($h);
        });
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($c, $d) use (&$ok, &$started, $onStart) {
            if (!$ok) return strlen($d); // an error page is never passed on
            if (!$started) { $started = true; if ($onStart) $onStart(); }
            echo $d; flush(); return strlen($d);
        });
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code === 200;
    }

    private function createCurl(string $url, string $method)
    {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        if (!empty($this->username) || !empty($this->password)) {
            // BASIC: ANY first tries without credentials and cannot resend the PUT body after a 401; the upload fails silently
            curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($ch, CURLOPT_USERPWD, $this->username . ':' . $this->password);
        }

        return $ch;
    }
}
