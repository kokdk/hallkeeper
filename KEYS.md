# 🔑 Keys and secrets

**No key, password or token is ever stored in this repository.** This file only says which keys exist, where they live, and how to add or remove them.

| Key | Lives in | Used for | Access |
|---|---|---|---|
| Deploy key (SSH, ed25519) | Private half: on the web server in `~/.ssh/` (file `salon_deploy`, mode 600). Public half: GitHub → repository **Settings → Deploy keys** | Lets the server's update job fetch this private repository | **Read only** ("Allow write access" is off) |
| Database credentials | `_private/config.php` on the server only | PHP connects to MySQL | Server only, never committed |
| `setup_key` | `_private/config.php` on the server only | Encrypts stored secrets (e.g. WebDAV password) | Do not change after first run |
| WebDAV password (optional) | `_private/config.php` on the server only | Backup copies to remote storage | Server only |

`.gitignore` blocks `_private/config.php`, `_private/storage/`, uploads, logs and archives, so they cannot be committed by mistake.

## ➕ Add (or replace) the deploy key

1. On the server, create a new key pair with no passphrase:
   ```bash
   ssh-keygen -t ed25519 -N "" -C "server-readonly" -f ~/.ssh/salon_deploy
   chmod 600 ~/.ssh/salon_deploy
   ```
2. Show the **public** half and copy it: `cat ~/.ssh/salon_deploy.pub`
3. On GitHub open the repository → **Settings → Deploy keys → Add deploy key**.
4. Give it a title (for example `server-readonly`), paste the public key, and leave **Allow write access unchecked**. Save.
5. The update job uses the key through the wrapper `~/salon-guncelleme/ssh.sh`, and the repository address from `~/salon-guncelleme/remote.txt`. Nothing else needs to change.

## ➖ Remove the deploy key

1. On GitHub: repository → **Settings → Deploy keys** → **Delete** next to the key. From that moment the server can no longer fetch.
2. On the server: delete `~/.ssh/salon_deploy` and `~/.ssh/salon_deploy.pub`.
3. Optional: remove the update job from cron (cPanel → **Cron Jobs**). The site keeps working; it only stops seeing new versions.

## 🚨 If a secret leaks

- **Deploy key:** delete it on GitHub first, then follow "Add" above to make a new one.
- **Database password:** change it in your hosting panel, then update `_private/config.php`.
- **`setup_key`:** changing it makes stored encrypted values unreadable; re-enter them (e.g. the WebDAV password) after the change.
