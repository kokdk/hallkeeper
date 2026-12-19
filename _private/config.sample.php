<?php
declare(strict_types=1);

// Database, WebDAV and system settings
return [
    'db' => [
        'host' => 'localhost',
        'name' => 'DATABASE_NAME',
        'user' => 'DATABASE_USER',
        'pass' => 'DATABASE_PASSWORD',
    ],
    'https'     => true,
    // Passkey domain (optional; empty = the domain the site is opened on). This domain and all its subdomains
    // (*.yourdomain) share the same passkey. Passkeys work over HTTPS only and can be turned off on the Permissions page.
    // 'passkey_rp_id' => 'panel.example.com',
    // GitHub webhook (webhook.php) secret: at least 20 characters, same as on GitHub. Empty = webhook off, cron is enough.
    // 'deploy_webhook_secret' => 'GITHUB_WEBHOOK_SECRET',
    'setup_key' => 'A_RANDOM_VALUE_OF_AT_LEAST_32_CHARACTERS',

    // Username of the owner account at the first start. If left empty there is no owner and every admin can manage halls.
    // Later the owner is changed on the Permissions page, not here.
    'room_manager' => '',

    // Last resort when the owner account and its recovery code are both lost: write the username that should be the owner,
    // open recover.php, enter the setup_key above as the code and choose a new password. Then remove the line again.
    // 'owner_recovery' => 'username',

    // WebDAV server
    // Remote server that photos, Excel reports and GeneralLog.txt are copied to in the background
    'webdav' => [
        'enabled'  => false, // Set to true to turn the WebDAV connection on
        'base_url' => 'https://dav.example.com/remote.php/webdav/', // Remote WebDAV address
        'username' => 'username', // WebDAV username
        'password' => 'webdav_password', // WebDAV password
        'root_dir' => 'logs', // Main folder name on the remote server (/logs/)
    ],
];
