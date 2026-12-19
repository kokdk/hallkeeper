# Installation guide

| Part | What you get | Needed? |
|---|---|---|
| [1. One-file installer](#1-one-file-installer) | A working panel, no PHP knowledge needed | Yes: part 1 **or** part 2 |
| [2. By hand or with Git](#2-by-hand-or-with-git) | The same panel, every step done yourself | Yes: part 1 **or** part 2 |
| [3. Updates from GitHub](#3-updates-from-github) | New versions appear in the panel; you approve them with one tap | Recommended |
| [4. Webhook](#4-webhook-see-new-versions-at-once) | New versions appear within seconds, not minutes | Optional, only for your own copy of the repository |

**What you need:** web hosting with Apache and `.htaccess`, PHP 8.2 (`pdo_mysql`, `zip`, `openssl`, `curl`, `mbstring`), HTTPS on your domain, and an empty MySQL or MariaDB database. The examples use cPanel; other hosting panels have the same pages under similar names.

## 1. One-file installer

1. **Make the database.** In cPanel open **MySQL Databases**, create a database and a user, then use **Add User To Database** and tick **ALL PRIVILEGES**. Keep the three values: database name, user name, password.
2. **Get the file.** Open [`deploy/install.php`](../deploy/install.php) on GitHub and press **Download raw file**.
3. **Upload it** with the File Manager of your hosting to the folder of your domain or subdomain (usually `public_html`). Upload only this file.
4. **Open** `https://your-domain/install.php` and follow the steps.
5. **Sign in** with user name `kokdk` and password `kokdk`, and choose your own password at once.
6. **Make a recovery code.** Open **Permissions**, type your password under **Recovery code** and press **Create recovery code**. Write it down outside the panel; it is shown only once. Without it, getting back in after a lost password needs access to your hosting ([how](PERMISSIONS.md#if-the-owner-is-locked-out)).
7. **Choose who sees what** on the same page: guests, each user, passkeys, report approval and phone notifications.

To use the panel like an app, with notifications, see [On your phone](../README.md#-on-your-phone).

### What is the install code?

On the first visit the installer makes a small file, `install-code.php`, next to itself and asks for the code in it. Open that file in the same File Manager you uploaded `install.php` with (choose **View** or **Edit**), read the 10 characters and type them on the page. You do not need FTP.

**Why:** until the installation is finished, anyone who knows the address can open the page. A stranger could type the details of their own database and take over your site. Only someone who can sign in to your hosting can read the code, so it works like a courier asking for your ID at the door. You type it once, and the file is deleted at the end.

### If something goes wrong

Every problem is shown with what happened and how to fix it. Fix it and press the button again; the installer goes on from where it stopped. It never changes another website, a database that has tables, or a panel that is already installed.

If your server cannot reach GitHub, download **Source code (zip)** from the [latest release](https://github.com/kokdk/hallkeeper/releases/latest), upload the zip next to `install.php` without unpacking it, and press the button again.

## 2. By hand or with Git

1. **Put the files in the web folder.** Choose one way:
   - **Zip:** download **Source code (zip)** from the [latest release](https://github.com/kokdk/hallkeeper/releases/latest), unpack it, and upload what is inside the `hallkeeper-…` folder. Then add the [`.htaccess`](../.htaccess) file from the repository; the zip does not contain it.
   - **Git**, in the Terminal of your hosting:
     ```bash
     git clone https://github.com/kokdk/hallkeeper.git ~/hallkeeper
     cd ~/hallkeeper
     git archive HEAD | tar -x -C ~/public_html
     cp .htaccess ~/public_html/
     ```
     Do not clone straight into the web folder: visitors could then read the `.git` folder. Copying `.htaccess` can reset the PHP version, so choose PHP 8.2 again in **MultiPHP Manager**.
2. **Make the settings file.** Copy `_private/config.sample.php` to `_private/config.php` and fill in:
   - the database host, name, user and password
   - `setup_key`: a random value of at least 32 characters (`openssl rand -hex 32`). It encrypts stored secrets; do not change it later.
   - `room_manager`: the user name of the owner account, `kokdk` on a fresh install (later the owner is changed on the Permissions page, not here)
   - `webdav`: optional, for backups
3. **Create the tables.** In phpMyAdmin choose your empty database and import `sql/schema.sql`.
4. **Sign in** with `kokdk` / `kokdk` and choose your own password. You can rename the account later; it stays the owner. Then open **Permissions** and make a **recovery code**, so you can get back in if you ever lose the password.
5. Open **Permissions** to choose what guests and each user can see.

Optional: write the name for the footer in `_private/site_owner.txt`.

## 3. Updates from GitHub

A small job on your server looks at GitHub every 5 minutes and lists new versions on the owner-only **Versions** page. **It never changes the site by itself.** You read the notes and tap **Apply**; the job first backs up the files and the database. You can also go back to an earlier version.

**The hosting must have** cron jobs, `git` and `mysqldump`, and the web folder must be directly in your home folder, for example `~/public_html` or `~/panel.example.com`.

Do this once, in the Terminal of your hosting (the File Manager works too; these are only a folder and small text files):

```bash
mkdir -p ~/salon-guncelleme
cp ~/public_html/deploy/updater.php ~/salon-guncelleme/
echo "https://github.com/kokdk/hallkeeper.git" > ~/salon-guncelleme/remote.txt
```

If the panel is not in `public_html`, use your folder in the `cp` line and write its name in one more file:

```bash
echo "panel.example.com" > ~/salon-guncelleme/web.txt
```

Then add the cron job: cPanel → **Cron Jobs**, every 5 minutes (`*/5 * * * *`), with this command:

```bash
/opt/cpanel/ea-php82/root/usr/bin/php $HOME/salon-guncelleme/updater.php > /dev/null 2>&1
```

On other hosting, replace the first part with the path of PHP 8.2 for the command line.

**Check:** after 5 minutes open **Versions** in the menu of the owner account. It shows “Last check” with the time. The job does not know yet which version you installed, so apply the newest one once; from then on it knows.

The list also shows betas, such as `26.2 Beta 6`. If you want only main releases, wait for an entry without “Beta”.

The same cron job makes the nightly backup when WebDAV is on; see [RESTORE.md](RESTORE.md).

### Your own changes: use a fork

To change the code yourself, press **Fork** on GitHub and write the address of your fork in `remote.txt`. What you push to the `main` branch of your fork then shows on your Versions page. Use **Sync fork** on GitHub to bring in new HallKeeper versions. The license (AGPL-3.0) asks you to offer your changed source code to the people who use your site.

### Private repository

The job needs a read-only key only if your repository is private. Make the key as in [KEYS.md](../KEYS.md), then:

```bash
echo "ssh://git@ssh.github.com:443/OWNER/REPO.git" > ~/salon-guncelleme/remote.txt
printf '#!/bin/sh\nexec ssh -i "$HOME/.ssh/salon_deploy" -o IdentitiesOnly=yes "$@"\n' > ~/salon-guncelleme/ssh.sh
chmod 700 ~/salon-guncelleme/ssh.sh
~/salon-guncelleme/ssh.sh -T -p 443 git@ssh.github.com
```

The last line asks once whether you trust GitHub's server. Compare the fingerprint with [GitHub's list](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/githubs-ssh-key-fingerprints) and answer `yes`.

## 4. Webhook: see new versions at once

Without a webhook the server asks GitHub every 5 minutes. With a webhook GitHub tells the server right after a push. Set up part 3 first; the webhook only starts that job.

**You can add a webhook only to a repository you own**, so this is for your fork or your own copy. If you follow the original repository, the cron job is all you need.

1. **Make a secret.** In the Terminal run `openssl rand -hex 32`, or use any random text of at least 20 characters.
2. **Write it on the server.** Open `_private/config.php` and add this line inside the list:
   ```php
   'deploy_webhook_secret' => 'YOUR-SECRET',
   ```
3. **Write it on GitHub.** Open your repository → **Settings → Webhooks → Add webhook**:
   - Payload URL: `https://your-domain/webhook.php`
   - Content type: `application/json`
   - Secret: the same text
   - Which events: **Just the push event**
4. **Check.** Open the webhook on GitHub and look at **Recent Deliveries**. The first one should say `200` and `pong`.

The webhook never changes the site. It only makes a new version appear on the Versions page sooner.

## Common problems

| What you see | Why | What to do |
|---|---|---|
| Webhook answers `404` | The secret is missing in `config.php` or shorter than 20 characters | Add the line from step 2 |
| Webhook answers `403 bad signature` | The secret on GitHub is different | Copy the same text to both places, without spaces |
| Webhook answers `ignored` | The push was not to `main` | Normal; only `main` counts |
| `job not started; cron will fetch within 5 minutes` | The hosting does not allow `exec`, or part 3 is not set up | If part 3 is done, nothing: cron does the work |
| “Last check” on **Versions** has no time, or an old one | The cron job does not run | Check the PHP path in the cron command. Run it once in the Terminal without `> /dev/null 2>&1` to see the error |
| **Versions** says “Could not reach the repository” | Wrong address in `remote.txt`, no `git`, or a private repository without a key | Check `remote.txt`, then the private repository part above. The exact error is in `_private/storage/surumler.json` |
| “Backup failed, nothing was changed” | `mysqldump` is missing or the disk is full | Free some space, or ask your hosting company for `mysqldump` |
| PHP errors on every page after an update | The hosting chose another PHP version | Choose PHP 8.2 in **MultiPHP Manager** |

More: [how updates and rollback work](UPDATES.md) · [backups and restore](RESTORE.md) · [keys and secrets](../KEYS.md)
