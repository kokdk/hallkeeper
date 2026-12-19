# 🔑 Keys and secrets

**No key, password or token is ever stored in this repository.** This file only says which keys exist, where they live, and how to add or remove them.

| Key | Lives in | Used for | Access |
|---|---|---|---|
| Deploy key (SSH, ed25519) | Private half: on the web server in `~/.ssh/` (file `salon_deploy`, mode 600). Public half: GitHub → repository **Settings → Deploy keys** | Lets the server's update job fetch this repository | **Read only** ("Allow write access" is off) |
| Database credentials | `_private/config.php` on the server only | PHP connects to MySQL | Server only, never committed |
| Webhook secret (`deploy_webhook_secret`) | `_private/config.php` on the server, and in GitHub → **Settings → Webhooks** | Proves that a call to `webhook.php` really comes from GitHub | Server and GitHub only, never committed |
| `setup_key` | `_private/config.php` on the server only | Encrypts stored secrets (e.g. WebDAV password). Works as the recovery code only while the `owner_recovery` line is in `config.php` | Do not change after first run |
| Notification key (`push_vapid_secret`) | `settings` table in the database, encrypted with `setup_key`; made by the panel on first use | Signs phone notifications | Server only. Delete the row to make a new one; everyone then turns notifications on again |
| Owner recovery code | With the owner, outside the panel. The database keeps only its hash | Lets a locked-out owner back in | Make a new one on the Permissions page; the old one stops working |
| WebDAV password (optional) | `settings` table in the database, encrypted with `setup_key`, when entered on the panel's WebDAV page (recommended). Or `_private/config.php` on the server; the panel's value is used first | Backup copies to remote storage | Server only |

`.gitignore` blocks `_private/config.php`, `_private/storage/`, uploads, logs and archives, so they cannot be committed by mistake.

## ➕ Add (or replace) the deploy key

Only a **private** repository needs a deploy key. The public HallKeeper repository and public forks are fetched over HTTPS without a key.

1. On the server, create a new key pair with no passphrase:
   ```bash
   ssh-keygen -t ed25519 -N "" -C "server-readonly" -f ~/.ssh/salon_deploy
   chmod 600 ~/.ssh/salon_deploy
   ```
2. Show the **public** half and copy it: `cat ~/.ssh/salon_deploy.pub`
3. On GitHub open the repository → **Settings → Deploy keys → Add deploy key**.
4. Give it a title (for example `server-readonly`), paste the public key, and leave **Allow write access unchecked**. Save.
5. The update job uses the key through the wrapper `~/salon-guncelleme/ssh.sh`, and the repository address from `~/salon-guncelleme/remote.txt`. How to make both files: [docs/INSTALL.md, part 3](docs/INSTALL.md#private-repository).

## ➕ Add (or replace) the webhook secret

Follow [docs/INSTALL.md, part 4](docs/INSTALL.md#4-webhook-see-new-versions-at-once). To replace it, use a new value in both places: `_private/config.php` and GitHub → **Settings → Webhooks**.

To turn it off, delete the webhook on GitHub and remove the line from `config.php` (the endpoint then returns 404). Cron keeps fetching.

## ➖ Remove the deploy key

1. On GitHub: repository → **Settings → Deploy keys** → **Delete** next to the key. From that moment the server can no longer fetch.
2. On the server: delete `~/.ssh/salon_deploy` and `~/.ssh/salon_deploy.pub`.
3. Optional: remove the update job from cron (cPanel → **Cron Jobs**). The site keeps working; it only stops seeing new versions.

## 🚨 If a secret leaks

- **Deploy key:** delete it on GitHub first, then follow "Add" above to make a new one.
- **Database password:** change it in your hosting panel, then update `_private/config.php`.
- **`setup_key`:** changing it makes stored encrypted values unreadable; re-enter them (e.g. the WebDAV password) after the change.
