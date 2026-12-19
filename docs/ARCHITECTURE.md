# Architecture

This is a plain PHP application with one PHP file per page. Every page starts by loading `_private/src/bootstrap.php` and calling `secure_start()`. Pages that draw the shared layout also load `_private/src/ui.php`.

## Pages (web root)

| File | Purpose | Gate |
|---|---|---|
| `index.php` | Weekly program and calendar per room, summary cards, room notes and inventory shortcuts | `program.view` (guests sent to the first module they may see) |
| `schedule_edit.php` | Add, edit or delete a class or event | `program.add` / `edit` / `del` |
| `schedule_quick_book.php` | Quick booking of a free slot, with a clash check | `program.add` |
| `schedule_override.php` | One-day change to a class: move, change time or cancel | `program.edit` |
| `incidents.php` | Incident list (cards or list), filters, Excel import | `incidents.*` |
| `incident.php` | Detail page for one incident | `incidents.view` |
| `image_view.php` | Serves incident photos | login |
| `weekly_reports.php` | Write or upload weekly plans and summaries; export to Word, Excel or PDF | `weekly.*` (exports need login) |
| `reports.php` | Request a room event report; after an approval (or at once when approval is off) a password-protected Excel file is built | `reports.*`, login |
| `report_download.php` | Download a finished report (the user who asked for it, or an admin) | login + `reports.view` |
| `report_verify.php` | Check whether a report file still matches the original on the server | login + `reports.view` |
| `rooms.php` | Add, edit or delete rooms | `rooms.*` |
| `inventory.php` | Room notes and inventory (equipment assignment) records | `notes.*`, `zimmet.*` |
| `admin.php` | User list | `users.view` |
| `user.php` | Settings and permission checkmarks for one user | `users.edit` |
| `permissions.php` | Permissions overview and the guest box | owner only |
| `deleted.php` | Deleted-items bin: restore or remove for good | owner only |
| `versions.php` | Versions: review, apply and roll back updates (see UPDATES.md) | `versions.*` |
| `backups.php` | Past backups on WebDAV | `versions.backup` |
| `activity_log.php` | Audit log with filters | `audit.view` |
| `view_logs.php` | System log files | `logs.view` |
| `webdav_status.php` | WebDAV settings and sync status | `webdav.view` |
| `profile.php` | Own profile and password change | login |
| `push.php` | Turns phone notifications on or off (JSON) | `reports.edit`, login |
| `passkey.php` | Adds a passkey and signs in with one (JSON) | login to add, public to sign in; only over HTTPS while passkeys are on |
| `webhook.php` | Starts the update job after a push to GitHub | signed by GitHub; a plain 404 without `deploy_webhook_secret` |
| `recover.php` | Way back in for a locked-out owner | public, only while a recovery code or the `owner_recovery` line exists |
| `login.php`, `logout.php` | Log in and log out | public |
| `trap_bot.php` | Honeypot link for scrapers | public |

## Shared code (`_private/src`)

- `bootstrap.php`: config, the database connection (PDO, strict SQL mode, venue time zone), session and security headers, bot and rate limits, CSRF, AES-256 encryption for stored secrets, settings, the audit log, login, permissions (`can`, `require_view`, `require_can`, `not_found`), the deleted-items bin helpers, notifications and validation helpers.
- `ui.php`: the shared layout (header, navigation, bottom dock) and the program and event queries for the calendar.
- `conflicts.php`: works out which dates a class or event repeats on, applies one-day changes, and checks for clashes.
- `owner.php`: who the owner is, handing the ownership over, the recovery code and the `owner_recovery` line.
- `report_build.php`: builds, encrypts and files a requested report, after an approval or without one.
- `push.php`: phone notifications (Web Push) without a library or an outside account. `push.js` is the page side, `sw.js` the service worker that shows the notification.
- `passkey.php`: checks passkeys (WebAuthn) without a library. `passkey.js` is the page side.
- `i18n.php`, `lang_tr.php`, `lang_tr_reports.php`: the language switch and the Turkish texts.
- `backup.php`: database and site backups, and the shareable copy without secrets.
- `user_actions.php`: adding, editing and deleting users. Used by both `admin.php` and `user.php`.
- `weekly_report.php`: reads Word `.docx` files into sections and builds weekly report exports.
- `xlsx.php`: a small Excel writer with no extra libraries, plus password-protected report files.
- `report_verify.php`: opens a report file sent back by a user and compares it with the original.
- `webdav.php`, `sync_service.php`: the WebDAV client (settings stored encrypted) and the sync of files and logs.
- `report_template.docx`: the Word template for report exports.

## Server jobs (`deploy`)

Never served to visitors; `install.php` runs only as a copy you upload to the web folder yourself.

- `install.php`: the one-file installer (see INSTALL.md).
- `updater.php`: fetches new versions and applies the approved one, from cron (see UPDATES.md).
- `backup.php`: the nightly backup to WebDAV (see RESTORE.md).

## Database tables

| Table | Holds |
|---|---|
| `users` | accounts: username, optional email and phone, password hash, role (`admin` / `editor`), active flag |
| `rooms` | rooms and halls, with their display order |
| `schedule` | recurring classes and one-off events |
| `schedule_overrides` | one-day changes: move, change time or cancel |
| `incidents` | faults, with severity, status and time |
| `attachments` | photos and files linked to incidents or events |
| `reports` | room event report requests and their status |
| `weekly_reports` | weekly plan or summary, one per week and type |
| `room_notes` | notes for each room |
| `handovers` | inventory assignments: who, which item, date given and date returned |
| `user_permissions` | permission overrides for each user (see PERMISSIONS.md) |
| `guest_access` | modules that guests can see |
| `trash` | JSON copies of deleted records and their linked rows |
| `notifications` | notifications for each user |
| `passkeys` | public keys of passkeys, with name and last use (made on first use) |
| `push_subscriptions` | phones that get a notification for new report requests (made on first use) |
| `settings` | key and value settings (WebDAV secrets are stored encrypted) |
| `audit_log` | who did what, with the time, IP address and browser |
| `login_attempts` | failed logins, used for the rate limit |
