# Updates and rollback

The goal: the owner can update the live panel from the panel itself, see what changed, and go back if something breaks. GitHub is not needed for any of this.

How to set it up: [INSTALL.md](INSTALL.md), parts 3 and 4.

## How it works

1. **Push.** New code is pushed to the GitHub repository. Each version has short change notes.
2. **Fetch.** A GitHub webhook (`webhook.php`, push to `main`, signed with the shared secret) starts the server's update job at once. The cron job every 5 minutes stays as a fallback. The job fetches over HTTPS, or with a read-only deploy key if the repository is private. It **never applies anything by itself**. It only stores the new version as pending.
3. **Review.** The `Versions` page (`versions.php`) shows the version to apply in a coloured frame. Tap it to see its change notes and the files it changes.
4. **Apply.** The owner taps **Apply** and confirms. The page starts the job at once (cron picks it up if it cannot). The server first takes a **backup (files and database)**, then applies the new files and runs any new migrations.
5. **Roll back.** The page lists the last 20 applied versions. **Roll back** first shows what will be undone, then restores the chosen version after the owner confirms.

```mermaid
flowchart TD
    A[Developer pushes to repo] --> B[GitHub webhook starts the job at once<br/>cron every 5 min as fallback<br/>git fetch with read-only deploy key]
    B --> C[New version stored as pending<br/>nothing applied]
    C --> D[Owner opens Versions page<br/>change notes + changed files]
    D --> E{Owner taps Apply<br/>and confirms?}
    E -- no --> C
    E -- yes --> F[Automatic backup<br/>files + database]
    F --> G[Apply files<br/>run new migrations forward]
    G --> H[Version added to history<br/>last 20 kept]
    H --> I{Problem?}
    I -- yes --> J[Owner taps Roll back<br/>confirm shows what will be undone]
    J --> K[Files restored to chosen version]
    K --> L[Database restore from backup<br/>manual, only if needed]
```

## Progress and overlap

- While an update runs, the job writes its current step to `_private/storage/surum_durum.json`. The Versions page shows the steps and refreshes every 10 seconds.
- Only one update at a time: the job holds a file lock, and the page refuses a new approval while one is queued or running. A job that has not moved for 20 minutes no longer blocks new approvals.
- After a successful apply, the job copies the new `deploy/updater.php` over its installed copy if it changed and passes `php -l`.
- The Versions page does the same when the owner opens it (only if an installed copy already exists and no update is running). So a new job version arrives with the next approval and needs no manual step.

- With WebDAV on, the job also copies both backups to WebDAV (`yedekler/surum-oncesi/`), unless the owner turned it off on the Permissions page. It runs the panel's WebDAV client in a separate process, so a failure is only reported, never fatal.

- The root `.htaccess` is not in the archive (`.gitattributes`), because cPanel's MultiPHP Manager writes the PHP version into it. The job writes the version's `.htaccess` itself and keeps the block between `# php -- BEGIN cPanel-generated handler` and `# php -- END …`. If the site ever shows PHP syntax errors after an update, set PHP 8.2 again in cPanel → MultiPHP Manager.

## Starting the job at once

- `webhook.php` checks GitHub's `X-Hub-Signature-256` against `deploy_webhook_secret` in `config.php` and only reacts to pushes to `main`. Without the secret it is a plain 404. Setup steps are in [INSTALL.md](INSTALL.md#4-webhook-see-new-versions-at-once).
- The webhook and the Apply button start `~/salon-guncelleme/updater.php now` in the background (`exec`, PHP CLI path from the job's last run). If `exec` is disabled or the job is not installed, nothing breaks: cron does it within 5 minutes.
- A `now` run waits (up to 15 minutes) for a running job to finish instead of skipping, so a push or an approval made during a run is not lost.

## Rules

- **Only the owner sees this, and the people the owner chose.** Seeing the page, seeing the backups, going back to an older version and applying updates are four separate checkmarks ([PERMISSIONS.md](PERMISSIONS.md)). For everyone else the Versions page is a plain 404, the same as other hidden pages.
- **Nothing is applied automatically.** Fetching and applying are separate steps, and applying always needs the owner's confirmation.
- **Database migrations only move forward.** A rollback restores **files only**. If the database also has to go back, restore it by hand from the backup taken before that version was applied. Migrations are written to be safe to run more than once and never delete data.
- **Secrets are never touched.** `_private/config.php`, `_private/storage/` and the uploads are not in the repository, so an update or rollback never overwrites them.
- **Audit.** Every request to apply or roll back a version is written to the audit log. Fetches and the result of the job are not yet.
- **Deploy key.** The server's key can only read the repository. It cannot push.
