# Changelog

Newest version first. Database changes are listed with their migration file in `sql/`.

How versions are named:

- **26.1 Aurora**: a main release. 26 is the year, 1 is the release of that year, and the name changes once a year.
- **26.1.1 Aurora**: a small release with fixes only.
- **26.2 Beta 1 (date)**: work towards the next main release. Every update pushed to the repository is a beta.

Versions before this naming are numbered v1 to v33.

## 26.2 Beta 5 (19 December 2026)
- **Versions page:** the version to apply stands out in a coloured frame and opens with a tap. The list of changed files no longer shows the author and date as files, and the newest version is never called a rollback.
- **Versions permissions:** the owner can let someone see the Versions page, see the backups, go back to an older version or apply updates, each with its own checkmark. All are off at first.
- **Reports without approval:** a site-wide switch and a checkmark per person. The file gets a random password that the requester and the administrators see. Approval stays on unless the owner turns it off.
- **Report messages:** requests are shown as being processed. The reason of a rejection is optional and only administrators and approvers see it.
- **Phone notifications** for new report requests, for people who can approve them. Off until each person turns them on.
- **Ownership:** it can be handed over to another administrator, who accepts with their own password. Renaming the owner account no longer needs a change in `config.php`.
- **Recovery:** a one-time recovery code for the owner, and an `owner_recovery` line in `config.php` as the last resort. See [PERMISSIONS.md](PERMISSIONS.md#owner-account).
- **Security:** after a password change, the other open sessions of that account are signed out.
- **New User** button on the Permissions page.
- Database: `sql/migrate_v26_2_push.sql` adds the table `push_subscriptions`.

## 26.2 Beta 4 (19 December 2026)
- README: credit line at the bottom.
- No code or database changes.

## 26.2 Beta 3 (19 December 2026)
- New guide, [INSTALL.md](INSTALL.md): the installer and its install code, installing by hand or with Git, the update job that gets new versions from GitHub, and the webhook, with a table of common problems. Setting up the update job was not written down before.
- The update job also works when the panel is not in `public_html`: put the folder name in `~/salon-guncelleme/web.txt`. Without that file nothing changes.
- Fixed: on a fresh install the update job could not save the version list, because `_private/storage/` did not exist yet.
- Fixed: the backup before an update failed if the database password had a quotation mark or a backslash.
- Fixed: after a failed update the Versions page showed that version as the one on the site.
- No database changes.

## 26.2 Beta 2 (19 December 2026)
- New: `deploy/install.php`, a single file that installs the panel on ordinary hosting. It checks the server, downloads the latest main release, creates the tables and writes `_private/config.php`. Every problem is shown with what happened and how to fix it, and an interrupted installation goes on from where it stopped.
- It asks for a code that only the owner of the hosting account can read, refuses a folder with another website, a database with tables and an installed panel, stops if the server leaves `_private/` open, and deletes itself at the end.
- Nothing changes for installed panels. No database changes.

## 26.2 Beta 1 (19 December 2026)
- Only the version names changed, as described above. The first release, v33, is now called 26.1 Aurora.
- No code or database changes.

## 26.1 Aurora (v33)
- New: Verify Report, a button on the Reports page. Pick a report file and the panel says whether it is the original, was only saved again with the same contents, or was changed (with the addresses of the changed cells). The original is never shown and the uploaded file is not kept.
- New reports carry their number in the Excel sheet name, which is how the original is found. Reports approved before this version are recognised as unchanged files; if they were changed, the panel only says they could not be verified.
- Only cell contents are compared, not looks (colours, widths, zoom). Hidden rows and columns are pointed out.
- No database changes.

## v32
- Approved hall reports are now password-protected Excel files (`.xlsx`) instead of encrypted zips: Excel asks for the password each time the file is opened. AES-256 as before; if it is not available, the report is not created and there is no fallback to a weaker method.
- Reports approved earlier stay as zips and can still be downloaded.
- No database changes.

## v31
- Fixed: approved reports could not be saved when the `_private/storage/reports` folder had file permissions (644) instead of folder permissions. The panel now corrects the folder permission itself (755). The v30 workaround did not solve this and was removed.
- No database changes.

## v30
- Fixed: on some hosts an approved report could not be saved ("zip open failed (code 5)"). The zip is now built in the temp folder and then copied.
- One leftover Turkish column title on the WebDAV page is now English.
- No database changes.

## v29
- README: screenshots from a demo install with invented data, each with a description for screen readers.
- The top bar shows HallKeeper instead of the old name, and the search box no longer shows sample names.
- No database changes.

## v28
- The code, page texts, comments and file names are now English. Turkish stays as a language option (footer switch) and lives in `_private/src/lang_tr.php` and `lang_tr_reports.php`.
- Pages renamed: `ariza` → `incident`, `kullanici` → `user`, `silinenler` → `deleted`, `surumler` → `versions`, `yedekler` → `backups`, `yetkiler` → `permissions`, `zimmet` → `inventory`. Old addresses are redirected (`.htaccess`).
- Nightly backups: English file and month names and an English guide (`README.txt`). The main folder is still `yedekler/`, and earlier backups stay as they are.
- Weekly report drafts follow the chosen language. Turkish and English Word files and Excel templates are both read.
- Example searches come from the site's own teachers and halls.
- Fixed: the Past backups page failed to open when there was a backup.
- Names kept on purpose, because existing installs depend on them: server paths (`~/salon-guncelleme/`, `~/.ssh/salon_deploy`), files in `_private/storage/`, the folders `yedekler/`, `yuklemeler/`, `raporlar/` and `gorseller/`, the `zimmet` permission key and the names of old `sql/migrate_*` files (a renamed migration would run again).
- Tests: every page was compared with v27 in both languages for a visitor, an editor and the owner; forms, Excel and Word import, reports, a backup to a local WebDAV server, permissions and an update from v22 were run locally on PHP 8.3. Not run on PHP 8.2 or against a real WebDAV service.
- No database changes.

## v27
- The project is now called HallKeeper: repository, documents, page titles, installable app name and passkey name.
- Server paths (`~/salon-guncelleme/`, `~/.ssh/salon_deploy`) keep their names, so existing installs keep updating.
- A theme chosen with the toggle must be chosen once more.
- No database changes.

## v26
- README: notes on the PHP version (8.2) and on contributing.
- Documentation only. No code or database changes.

## v25
- Added `SECURITY.md`: how to report a vulnerability privately. The README links to it.
- Documentation only. No code or database changes.

## v24
- HallKeeper is now free software under AGPL-3.0 (`LICENSE`). The footer links to the source code instead of "All Rights Reserved".
- Added the license notice for the Feather icons (`THIRD_PARTY_NOTICES.md`).
- No database changes.

## v23
- WebDAV: the server's certificate and host name are now checked on every request (connection test, backups, photos, reports and logs). A server that cannot prove its identity is refused before the password is sent. A WebDAV server with a self-signed certificate therefore no longer connects.
- After applying this version, run the connection test once on the WebDAV settings page. If it fails, the page shows the reason. Until it is fixed, new photos wait on the site and are moved later; the nightly backup shows the failure on the Versions page.
- Tests: connection test, upload, listing and download checked locally over HTTPS with a trusted certificate; an unknown certificate and a wrong host name were refused. Not run against a real WebDAV service.
- No database changes.

## v22
- Program > Halls: choosing a hall or a day no longer reloads the page. Only the hall section is replaced, the hall strip keeps its position and the chosen hall slides to the middle, so halls on the right (for example the last one) stay in view. The address bar still shows only the domain; refresh and the back/forward buttons return to the chosen hall and day.
- The chosen hall and day are also centred in their strips on a normal page load.
- If the request fails, the session has ended or the page is not allowed, the browser loads the page normally as before. Permissions and sign-in checks are unchanged (the server renders the same section).
- `app.js` cache key now follows the newest of `style.css` and `app.js`.
- Tests: hall/day switch, back button, fallback and other links checked locally in a simulated browser (jsdom). Not run on a real phone.
- No database changes.

## v21
- Report approval: if the server's zip library cannot use AES-256, the report zip falls back to classic ZIP password protection (the old fallback used a constant name that does not exist, so approval always failed). A report is still never saved without a password.
- When the report file cannot be saved, the reason goes to the server error log and to GeneralLog.txt (`RAPOR_HATA`).
- Report forms send only once: a second tap is ignored until the page reloads. The server also refuses a second pending request for the same hall and dates from the same user.
- Tests: zip encryption (AES and fallback) checked locally with the right and wrong password. The page flow was not run locally.
- No database changes.

## v20
- New fault photos (and any later uploads) go straight to WebDAV, to `yuklemeler/` under the project folder (`yuklemeler/gorseller/kayit_<id>_<time>/`), and are not kept on the site. They show in the panel as before: `image_view.php` passes them through the server, so the WebDAV address and password never reach the browser.
- If WebDAV cannot be reached, a photo waits on the site (`_private/storage/yuklemeler/`, not reachable from the web) and is moved after the next upload or by the 5-minute update job after 03:00. A local copy is removed only after the WebDAV copy is checked by size.
- Photos uploaded before v20 stay where they are and keep showing. Nothing is deleted on the site or on WebDAV.
- Photos are shown only to signed-in users who can view Faults. Only paths inside the photo folders are served.
- Tests: upload, display, refused fakes, access, pending and move were checked locally. A full test and review pass is still to do.
- No database changes.

## v19
- Past backups page (from the Versions page, owner only): browse the WebDAV `yedekler/` folder by year, month and day and download any file. Downloads pass through the server, so the WebDAV address and password never reach the browser; each download is written to the audit log and the general log. Only the backup folder layout is accepted as a path, so nothing outside `yedekler/` can be opened. Nothing can be deleted or uploaded from this page.
- Nightly backup: each day folder now holds two zips instead of the `veritabani/` and `site-dosyalari/` folders. `tam-yedek_*.zip` is the site as it is (`public_html/` with every file except `_private/config.php`, plus `veritabani/` with the full database dump); `bos-kurulum_*.zip` is a clean install (`public_html/` with the code only, plus the empty dump with the `kokdk` starter account). Both carry `BENI-OKU.txt`. The shareable database dump stays beside them as its own file. Extract a zip in the hosting home folder, so the dump stays outside the web root. Older backups are not changed.
- WebDAV "Check files" (Dry-Check): the general log is sent again before it is checked. It changes with every action and its upload after each line is best effort, so the check used to report a size mismatch for `logs/GeneralLog.txt` although the backups were fine.
- No database changes.

## v18
- Nightly backup to WebDAV (for example Yandex Disk), after 03:00 every night, started by the existing 5-minute update job (no new cron line). Each day gets its own folder: `yedekler/YYYY/MM-Month/DD-MM-YYYY/` under the WebDAV project folder, with
  - `veritabani/`: a full database dump to restore straight into the host, a shareable copy with passwords, keys, tokens, passkeys, e-mails, phones and IP addresses removed, and an empty structure-only dump for a fresh install (one starter account, user name `kokdk`, password `kokdk`),
  - `site-dosyalari/`: a zip of every file of the web root except `_private/config.php`, and an empty site package (the current code without uploads, storage or other site data) for a fresh install,
  - `BENI-OKU.txt`: a step-by-step restore and new-host install guide in Turkish.
  Backups are never deleted. Failures are retried up to 3 times a day. See [RESTORE.md](RESTORE.md).
- Versions page: new "Nightly backup" card with the last result and a "Back up now" button.
- WebDAV settings: the "Remote root folder" field is now the **Project folder** (for example `Proje Yedekleri/example-site`). Logs go to its `logs/`, backups to its `yedekler/`. The old value `logs` keeps the old layout. Folder names with spaces now work (each part of a remote path is URL-encoded).
- Backups taken before a version is applied are copied to `yedekler/surum-oncesi/` instead of `surum_yedekleri/`.
- Uploads to WebDAV may now take up to 15 minutes (was 30 seconds), so larger backups finish on slow links.
- Starter account for a fresh install: user name `kokdk`, password `kokdk`, in the empty backup dump and in `sql/schema.sql` (only when the users table is empty). Signing in with it opens only the profile page until a new password is set; every other address sends it back there. Existing accounts are not affected. The new password cannot be `kokdk` or the old one.
- Address bar shows only the domain: after each page loads the address becomes `/`. The real page is kept in the browser history, so refresh and the back button return to the same page; links and forms still go to their real pages. Page links can no longer be copied from the address bar.
- Versions page: only the newest unapplied version can be approved; it includes every earlier one. Older unapplied versions show as "Replaced by a newer version" with no button, and an approval sent for one of them (for example when a new version arrives while the page is open) is refused. Rolling back is unchanged.
- No database changes.

## v17
- Installable as a phone app: `manifest.webmanifest` plus PNG icons (192, 512, maskable 512, apple-touch 180) made from the mask icon, and the matching tags in the shared page head and on the sign-in page. Android Chrome offers "Install app"; on iPhone, "Add to Home Screen" opens it full screen with its own icon and name. No service worker, so nothing is cached offline. `.htaccess` serves `.webmanifest` with its proper type.
- Versions page: the update stages are now a stepper. Done steps are green, the current one is highlighted, a failed one is red and later ones are muted; the closing line is tinted by result.
- English wording: about 30 strings reworded to read naturally and use the same terms throughout (hall, not room; "No issues"; "Person in Charge"; "Handed over"; and similar). Two pages showed Turkish in English mode (the Weekly Reports empty note and the "Write Friday Summary" heading) and the users hint for non-owner admins; these are fixed.
- No database changes.

## v16
- GitHub webhook (`webhook.php`): a push to `main` makes the server fetch at once, so the new version shows on the Versions page without waiting for cron. Applying still needs the owner's approval. Signed with a secret kept only in `config.php` and on GitHub; off (404) without it. Cron stays as a fallback.
- Approving a version on the Versions page now starts the update at once instead of waiting up to 5 minutes.
- Passkey sign-in can be turned off per user: each account's permissions now include "Passkey sign-in". When off, the account sees no Passkey card on its profile and cannot sign in with a passkey, even one it already added. On by default; the site-wide switch still applies.
- The name and role at the top of the user menu now open the profile page (the separate "Profile & Password" item is gone).
- The Passkey card is now at the top of the profile page.
- No database changes.

## v15b
- Fix: applying a version replaced the server's `.htaccess`, which lost cPanel's PHP version line and dropped the site to an old PHP ("unexpected '=>'" on every page). The root `.htaccess` is now left out of the archive; the update job writes the version's copy itself and keeps the server's PHP handler block.
- Fix: `deploy/` was left out of the archive, so the job's self-update never found the new file. It is now shipped, behind its own `Require all denied`.

## v15
- Owner only: a notice on every page when a new version is waiting, with an "Apply now" link to the Versions page. While an approved version is queued or being applied, the notice says so instead.
- Versions page shows each step of an update as it runs (check, file backup, database backup, apply files, database update) and refreshes itself until it ends.
- Updates can no longer overlap: while one is queued or running, no other version can be approved (buttons hidden, server-side check, and the request file is created atomically). The server job already runs under a lock.
- The server job now updates its own installed copy from `deploy/updater.php` after a successful apply (only if the new file passes `php -l`). The Versions page also installs it when the owner opens it, so no manual step is needed.
- When WebDAV is on, the backups taken for each update are also copied to WebDAV (folder `surum_yedekleri/`). The owner can turn this off on the Permissions page; the switch is shown only when WebDAV is on. A failed copy never stops the update and shows on the Versions page.
- The update job no longer stops when it cannot reach the database for migrations; the error is kept in its history.
- No database changes.

## v14
- Passkey sign-in (Face ID, fingerprint or device lock). Add one under Profile > Passkey; the sign-in page then offers "Sign in with a passkey" and suggests it above the keyboard on phones. Password sign-in stays.
- Passkeys work only over HTTPS. The owner can turn them on or off on the Permissions page (on by default); when off, nothing about passkeys is shown and the passkey endpoint returns 404.
- The passkey domain is the site's own host. Set `passkey_rp_id` in `_private/config.php` (for example your bare domain) to share one passkey across that domain and all its subdomains.
- Database: `sql/migrate_v14_passkeys.sql` (new `passkeys` table). The site also creates the table on first use, so no manual step is needed.

## v13c
- WebDAV sync (for example Yandex) now uploads files. It sends the login with every request, so uploads no longer fail silently after a successful connection test.
- No database changes.

## v13b
- On phones, the user menu no longer runs off the screen or under the bottom bar. If it is long, it scrolls inside itself.
- No database changes.

## v13
- The home page has a "Cards | List" toggle, like Incidents. The list view shows one line per event; tapping a line opens the same details. The choice is kept in a cookie.
- No database changes.

## v12 (in progress)
- The code now lives in a private GitHub repository.
- New owner-only `Versions` page (`versions.php`):
  - The server downloads new versions, but does not apply them by itself. The owner approves each one first.
  - The panel takes a backup automatically before it applies a version.
  - The owner can roll back to any of the last 20 versions.
- See [UPDATES.md](UPDATES.md).

## v11
- The Users page is simpler: a clean list of accounts. Tap a user to open a settings page with permissions as a vertical list of checkmarks (`user.php`).
- The Permissions page is simpler too: a list of accounts and a guest box.

## v10
- Incidents have a "Cards | List" toggle. The list view shows one line per incident.
- New incident detail page (`incident.php`).
- Record numbers are shown only to the owner account.
- New site icon (a smiling mask with colorful music notes) and a matching favicon.

## v9
- Weekly reports can be written inside the panel: a plan on Mondays and a summary on Fridays. Each one can be exported to Word, Excel or PDF.
- The permission system now has 11 modules.
- New guest row. The owner picks which modules visitors who are not logged in can see. By default guests see only the calendar. (`migrate_v9_ziyaretci.sql`)
- Hidden-not-locked rule: a page you may not see returns a plain 404.

## v8
- New deleted-items bin (`deleted.php`), for the owner only. Deleted records can be restored or removed for good. (`migrate_v8_silinenler.sql`)
- Full redesign for desktop and mobile: a bottom dock, summary cards, recent searches, and a thin loading line during page changes.
- Many incidents can be imported at once from an Excel template.
- PHP 8.2 settings are stricter: errors go to the log only, the session is stricter, and the security headers are tighter.

## v7
- Permissions are now set per module (view, add, edit and delete) for each user. Only the differences from the role defaults are stored. (`migrate_v7_yetkiler.sql`)

## v6
- New room notes and inventory (`zimmet`, equipment assignment) records. (`migrate_v6_derslik_zimmet.sql`)

## v5
- New install path for fresh setups.
- New page for uploading weekly reports (Word `.docx` files are read and split into sections). (`migrate_v5_haftalik_rapor.sql`)

## Earlier (v2 and v3)
- v2: added incidents, attachments, settings, report requests, notifications and one-day schedule changes. Users can log in with a username, phone number or email. (`migrate_v2.sql`)
- v3: security patch. Report file passwords are now stored encrypted instead of in plain text. (`migrate_v3_guvenlik.sql`)
