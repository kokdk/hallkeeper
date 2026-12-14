# Backups and restore

The panel backs itself up to WebDAV (for example Yandex Disk) every night. Each backup holds everything one person needs to bring the site back, on the same host or on a new one. Backups are never deleted.

## What is backed up, and where

Set the **Project folder** on the WebDAV settings page (for example `Proje Yedekleri/example-site`). Everything goes under it:

```
<project folder>/
├── logs/                          general log, report and image copies (as before)
└── yedekler/
    ├── surum-oncesi/              backups taken before each version is applied
    └── 2026/
        └── 12-Aralik/
            └── 15-12-2026/
                ├── veritabani/
                │   ├── tam-veritabani_15-12-2026_0300.sql            full database
                │   ├── paylasilabilir-veritabani_15-12-2026_0300.sql shareable copy (secrets removed)
                │   └── bos-veritabani-yapi_15-12-2026_0300.sql       empty: tables only, for a fresh install
                ├── site-dosyalari/
                │   ├── site-dosyalari_15-12-2026_0300.zip            every file of the web root
                │   └── bos-site-kurulum_15-12-2026_0300.zip          empty: current code without the site's data
                └── BENI-OKU.txt                                      restore guide (Turkish)
```

- Year, then `MM-Month` (Turkish month names without accents: `01-Ocak` … `12-Aralik`), then one folder per day, so no folder grows too large.
- The old value `logs` in the Project folder field keeps the old layout (everything at the WebDAV root).
- **Not in the backup:** `_private/config.php` and its copies. It holds the database password, `setup_key` and the webhook secret. Keep it on the server, or fill it in again (see below).
- A local copy is not kept on the server (the hosting disk is small); the WebDAV copy is checked by size after upload.

- **Full or empty.** `tam-veritabani` + `site-dosyalari` bring the site back as it was. `bos-veritabani-yapi` + `bos-site-kurulum` install the same version empty: every table with no rows except one starter account (user name `kokdk`, password `kokdk`; the panel asks for a new password at the first sign-in), and the code without uploads, `_private/storage/`, `.well-known/`, `site_owner.txt`, error logs and old archives (their `.htaccess` guard files are kept).

## When it runs

- The update job (`~/salon-guncelleme/updater.php`, cron every 5 minutes) starts `deploy/backup.php nightly` after 03:00 (Europe/Istanbul). The backup job runs once a day; if it fails it tries again up to 3 times, an hour apart. No extra cron line is needed.
- **Versions** page → **Nightly backup** shows the last result and has a **Back up now** button (owner only).
- Each run writes a line to the general log (`YEDEK` / `YEDEK_HATA`) and its status to `_private/storage/yedek_durum.json`.

## The shareable database copy

Meant for sending to someone else. It imports like the full one, but:

- Rows of `login_attempts` and `passkeys` are left out (their tables are kept).
- Any column whose name contains one of these words (split on `_`) is blanked: `pass, password, passwd, pwd, secret, token, hash, cred, credential, otp, totp, recovery, email, mail, phone, tel, gsm, ip, agent, webdav, smtp, api`. Examples: `pass_hash` (becomes `!`, so nobody can sign in), `file_password`, `file_token`, `email`, `phone`, `ip`, `user_agent`, `webdav_url`. The same keys are blanked inside JSON values (`audit_log.detail`, `trash.data`).
- In `settings`, values whose key also contains `key, user, username, url, host` are blanked (for example `webdav_password`, `webdav_username`, `webdav_url`).
- In every other text, e-mail addresses, phone numbers and IPv4 addresses become `[e-posta]`, `[telefon]`, `[ip]`.
- Free text (notes, descriptions) can still hold names; look through it before sharing.

The rules are in `_private/src/backup.php` (`BACKUP_SECRET_WORDS`, `BACKUP_SETTING_WORDS`, `BACKUP_DROP_ROWS`, `BACKUP_TEXT_MASKS`).

## Browse and download from the panel

Versions → **Past backups** opens the `yedekler/` folder by year, month and day. Each file has a Download button. Only the owner account can open the page (others get a plain 404), downloads pass through the server so the WebDAV password never reaches the browser, every download is logged, and nothing can be deleted or uploaded there.

## Restore on the same site

1. Download the day's folder.
2. **Database:** cPanel → phpMyAdmin → select the site's database → Import → `tam-veritabani_*.sql` → Go. Each table is dropped and recreated, so nothing needs deleting first.
3. **Files:** cPanel → File Manager → `public_html` → Upload `site-dosyalari_*.zip` → right-click → Extract into `public_html`, overwriting. The server's `_private/config.php` stays as it is.
4. Open the site and sign in.

## Install on a new host from a backup

Use `tam-veritabani` + `site-dosyalari` to move the site with its data, or `bos-veritabani-yapi` + `bos-site-kurulum` for an empty copy. For an empty copy set `room_manager` to `kokdk` in step 4 (or create your own account and use its name). Sign in with user name `kokdk` and password `kokdk`; the panel opens only the profile page until you set a new password.

1. **Host:** PHP 8.2 with `pdo_mysql`, `zip`, `curl`, `openssl`; MySQL or MariaDB; HTTPS. In cPanel pick PHP 8.2 in MultiPHP Manager.
2. **Database:** cPanel → MySQL Databases: create a database and a user, give the user all privileges on it.
3. **Files:** extract `site-dosyalari_*.zip` into `public_html`.
4. **Config:** copy `_private/config.sample.php` to `_private/config.php` and fill in by hand:
   - `db`: `host` (usually `localhost`), `name`, `user`, `pass` from step 2
   - `setup_key`: a random value of at least 32 characters
   - `room_manager`: the owner account's username
   - `deploy_webhook_secret`: only if the GitHub webhook is used (step 8)
5. **Database data:** import `tam-veritabani_*.sql` as in "Restore on the same site".
6. Sign in. If `setup_key` differs from the old one, stored secrets cannot be decrypted: enter the WebDAV password again on the WebDAV page and set the Project folder.
7. **Updates and nightly backup:** install the update job as in [UPDATES.md](UPDATES.md) and [KEYS.md](../KEYS.md) (deploy key, `~/salon-guncelleme/`), with this cron line (cPanel → Cron Jobs):
   ```
   */5 * * * * /opt/cpanel/ea-php82/root/usr/bin/php $HOME/salon-guncelleme/updater.php > /dev/null 2>&1
   ```
   The nightly backup needs nothing more.
8. **Webhook (optional):** GitHub → repository Settings → Webhooks → `https://<your-site>/webhook.php`, content type JSON, push events only, the same secret as `deploy_webhook_secret`.

## Checks run for this feature

`tests/` (kept out of the repository) ran a backup against a local WebDAV server and MariaDB: the full dump imported into an empty database with identical `CHECKSUM TABLE` results, the shareable dump imported and contained none of the seeded passwords, hashes, passkeys, e-mails, phones, IPs or WebDAV credentials, the archive matched the web root minus `config.php`, the empty dump imported with every table and only the starter account, the empty package held the code (migrations included) and no uploads, storage or config, and no password appeared in the status file, general log or request log.
