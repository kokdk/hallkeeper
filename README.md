<p align="center">
  <img src="docs/logo.svg" alt="HallKeeper logo" width="96" height="96">
</p>

<h1 align="center">HallKeeper</h1>

<p align="center">
  <b>The calm control room for a busy cultural venue.</b><br>
  Weekly program, room bookings, incidents and reports in one fast, private web panel.
</p>

<p align="center">
  <img alt="PHP 8.2" src="https://img.shields.io/badge/PHP-8.2-777BB4?logo=php&logoColor=white">
  <img alt="MySQL / MariaDB" src="https://img.shields.io/badge/MySQL%20%2F%20MariaDB-InnoDB-4479A1?logo=mariadb&logoColor=white">
  <img alt="Vanilla JS" src="https://img.shields.io/badge/JavaScript-vanilla-F7DF1E?logo=javascript&logoColor=black">
  <img alt="Mobile first" src="https://img.shields.io/badge/design-mobile%20first-10B981">
  <img alt="License: AGPL-3.0" src="https://img.shields.io/badge/license-AGPL--3.0-4F46E5">
</p>

<p align="center">
  <a href="#-features">Features</a> ·
  <a href="#-on-your-phone">On your phone</a> ·
  <a href="#-passkeys">Passkeys</a> ·
  <a href="#-screenshots">Screenshots</a> ·
  <a href="#-getting-started">Getting started</a> ·
  <a href="#-security">Security</a> ·
  <a href="#-updates--rollback">Updates</a> ·
  <a href="docs/RESTORE.md">Backups &amp; restore</a> ·
  <a href="docs/CHANGELOG.md">Changelog</a>
</p>

---

HallKeeper is a private web app for the people who keep a venue running: the staff who need to know which hall is free at 14:00, who reported the flickering stage light, and what this week's plan looks like. It runs on plain PHP and MySQL, fits on ordinary shared hosting, and needs no framework, no build step and no Composer packages.

<p align="center">
  <img src="docs/screenshots/desktop-home.png" alt="Home page on a desktop: an incident warning, a search box, summary cards for today, upcoming events, and the Saturday schedule by hall" width="900">
</p>

## ✨ Features

<table>
  <tr>
    <td width="50%" valign="top">
      <h3>📅 Weekly program</h3>
      Recurring classes and one-off events for every room, on a day-by-day timeline. Book a free slot in seconds, with a clash check, or make a one-day change: move a class, shift its time or cancel it.
    </td>
    <td width="50%" valign="top">
      <h3>🛠️ Incidents</h3>
      Report faults with photos, a severity and a status. Switch between cards and a compact one-line list, open a detail page for each one, or import many at once from an Excel template.
    </td>
  </tr>
  <tr>
    <td valign="top">
      <h3>📝 Weekly reports</h3>
      A plan on Monday and a summary on Friday, written in the panel or uploaded as Word files, then exported to Word, Excel or PDF.
    </td>
    <td valign="top">
      <h3>📊 Room event reports</h3>
      Staff request a report for a room and a date range. An admin approves it and the panel builds a password-protected Excel file. If you do not need approvals, the owner can turn them off for everyone or for one person; the file is then ready at once, with a password the panel makes. The person who asked sees the password of their own report, administrators see all of them.
    </td>
  </tr>
  <tr>
    <td valign="top">
      <h3>🔐 Fine-grained permissions</h3>
      View, add, edit and delete rights per module and per user, set with simple checkmarks. Guests see only what the owner allows.
    </td>
    <td valign="top">
      <h3>🗂️ Notes and inventory</h3>
      Short notes for each room, and a record of who was given which key or projector, and when it came back.
    </td>
  </tr>
  <tr>
    <td valign="top">
      <h3>♻️ Deleted-items bin</h3>
      Deleted events, incidents, notes and inventory records can be restored by the owner.
    </td>
    <td valign="top">
      <h3>🕵️ Audit log</h3>
      Logins, changes, exports and downloads are recorded with the user, time, IP address and browser.
    </td>
  </tr>
  <tr>
    <td valign="top">
      <h3>🔔 Phone notifications</h3>
      Optional. People who can approve reports get a notification on their phone for each new request. It shows no name and no hall, needs no outside service or account, and can be turned off per person or for the whole site.
    </td>
    <td valign="top">
      <h3>👑 Ownership and recovery</h3>
      One owner sets the permissions. The ownership can be handed over to another administrator from the panel, and a recovery code lets an owner who is locked out back in. See <a href="docs/PERMISSIONS.md#owner-account">Owner account</a>.
    </td>
  </tr>
  <tr>
    <td valign="top">
      <h3>🔑 Passkey sign-in</h3>
      Sign in with Face ID, a fingerprint or the device lock instead of a password. See <a href="#-passkeys">Passkeys</a>.
    </td>
    <td valign="top">
      <h3>📱 Works like an app</h3>
      Add it to the Home Screen and it opens full screen from its own icon. See <a href="#-on-your-phone">On your phone</a>.
    </td>
  </tr>
  <tr>
    <td valign="top">
      <h3>🌗 Light and dark themes</h3>
      Follows the system theme, with a one-tap toggle that is remembered on the device.
    </td>
    <td valign="top">
      <h3>☁️ WebDAV sync</h3>
      Optionally keeps new photos only on a remote WebDAV server (shown through the panel), copies reports and the general log there, and takes a nightly backup there (two zips each day: the full site with its database, and a clean empty install; plus a shareable database and a restore guide). The owner can browse past backups by year, month and day and download them from the panel. See <a href="docs/RESTORE.md">Backups &amp; restore</a>.
    </td>
  </tr>
</table>

## 📱 On your phone

HallKeeper is a website, but on a phone it looks and feels like an app. There is nothing to download from a store.

<p align="center">
  <img src="docs/screenshots/mobile-app.png" alt="Three phone screens of the panel without an address bar: the home page, the hours of one hall, and phone notifications turned on. A menu with Calendar, Halls, Search, Today and You floats at the bottom." width="900">
</p>

- **Its own icon, full screen.** No address bar and no browser buttons, only the panel and its menu at the bottom.
- **iPhone and iPad:** open the site in Safari, tap **Share**, then **Add to Home Screen**.
- **Android:** open the site in Chrome, open the menu (⋮), then tap **Add to Home screen** or **Install app**.
- **Notifications:** people who can approve reports open the panel from the new icon and tap **Turn on notifications**. **Send a test** on the Profile page shows whether it works. On an iPhone this needs iOS 16.4 or later.

## 🔑 Passkeys

Nothing to remember, nothing to type.

<p align="center">
  <img src="docs/screenshots/mobile-passkey.png" alt="Two phone screens: the sign-in page with the Sign in with a passkey button, and the passkey list on the Profile page" width="720">
</p>

1. Sign in once with your password and open **Profile**.
2. Under **Passkey**, type a name for the device and tap **Add passkey**.
3. Next time tap **Sign in with a passkey**.

Your face or fingerprint never leaves the device. The server keeps only a public key, which cannot be used to sign in. Passwords keep working, a lost device can be removed from the list, and the owner can turn passkeys off for the whole site or for one person. Passkeys need HTTPS.

## 🖼️ Screenshots

All screenshots show the real panel with a demo database of invented rooms, people and events. The phone frames are drawn.

<table>
  <tr>
    <th>Desktop</th>
    <th>Desktop</th>
  </tr>
  <tr>
    <td><img src="docs/screenshots/desktop-incidents.png" alt="Incident list: each card shows priority, status, hall, title and who reported it, with a Mark as Resolved button"><br><sub>Incidents with severity and status</sub></td>
    <td><img src="docs/screenshots/desktop-weekly-reports.png" alt="Weekly reports: the Monday plan and the Friday summary of one week side by side, with Word, Excel and PDF downloads"><br><sub>Weekly plans and summaries</sub></td>
  </tr>
  <tr>
    <td><img src="docs/screenshots/desktop-halls.png" alt="Timeline of one hall: day and hall buttons, room notes, and the busy and free hours of the day"><br><sub>Busy and free hours of a hall</sub></td>
    <td><img src="docs/screenshots/desktop-user-permissions.png" alt="Permissions of one user as a list of checkmarks for each section"><br><sub>Permissions as checkmarks</sub></td>
  </tr>
  <tr>
    <td colspan="2" align="center"><img src="docs/screenshots/desktop-site-settings.png" alt="Owner settings: switches for passkey sign-in, report approval and phone notifications, and the recovery code below them" width="720"><br><sub>Site settings and the recovery code, for the owner only</sub></td>
  </tr>
  <tr>
    <th colspan="2">Dark mode</th>
  </tr>
  <tr>
    <td colspan="2" align="center"><img src="docs/screenshots/desktop-home-dark.png" alt="The same home page in dark mode" width="720"></td>
  </tr>
</table>

<table>
  <tr>
    <th>Mobile: calendar</th>
    <th>Mobile: incidents</th>
    <th>Mobile: user settings</th>
  </tr>
  <tr>
    <td><img src="docs/screenshots/mobile-home.png" alt="Home page on a phone, with a floating menu at the bottom" width="260"></td>
    <td><img src="docs/screenshots/mobile-incidents.png" alt="Incident list on a phone, with filters and the first incident card" width="260"></td>
    <td><img src="docs/screenshots/mobile-user-permissions.png" alt="Settings of one user on a phone: name, e-mail, role and account status" width="260"></td>
  </tr>
</table>

## ⚙️ How it works

Every request passes the same gates before a page is drawn. A missing permission and a page that does not exist look exactly the same.

```mermaid
flowchart TD
    A[Browser request] --> B[.htaccess<br/>HTTPS redirect, deny _private/ and sql/]
    B --> C[page.php]
    C --> D[secure_start<br/>headers, session, bot filter, rate limit]
    D --> E{Logged in?}
    E -- no --> F{Guest allowed<br/>for this module?}
    F -- no --> N[Plain 404]
    F -- yes --> V[Read-only view]
    E -- yes --> G{"can(module, action)?"}
    G -- no --> N
    G -- yes --> H{POST?}
    H -- yes --> I[CSRF + origin check] --> J[Database write + audit log]
    H -- no --> K[Render page via ui.php]
    J --> K
```

## 🧰 Tech stack

| Layer | Choice |
|---|---|
| Server | PHP 8.2 with `strict_types`, PDO, ZipArchive, cURL, OpenSSL |
| Database | MySQL or MariaDB, InnoDB, `utf8mb4` |
| Front end | Vanilla JavaScript (`app.js`) and one stylesheet (`style.css`) |
| Office files | Small built-in Excel and Word writers, no third-party libraries |
| Hosting | Any shared host with Apache and `.htaccess` |

## 📁 Folder structure

```
/                       public pages (*.php), app.js, style.css, favicon.svg
├── _private/           never served (.htaccess: Require all denied)
│   ├── config.sample.php   copy to config.php and fill in
│   ├── src/                shared code: bootstrap, ui, permissions, WebDAV, Excel, Word
│   └── storage/            logs and generated files (not in the repo)
├── deploy/             server-side updater, run from cron (CLI only)
├── sql/                migrations (never served)
└── docs/               documentation and screenshots
```

See [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) for what each page and table does.

## 🚀 Getting started

You need web hosting with PHP 8.2, HTTPS and an empty MySQL or MariaDB database.

1. Open [`deploy/install.php`](https://github.com/kokdk/hallkeeper/blob/main/deploy/install.php), press “Download raw file” and upload only this file to the folder of your (sub)domain.
2. Open `https://your-domain/install.php` and follow the four steps. It checks the server, downloads HallKeeper, creates the tables and writes the settings file. If something is wrong, it says what happened and how to fix it, and goes on from where it stopped.
3. Sign in with the starter account (user name `kokdk`, password `kokdk`) and choose your own password. The installer deletes itself.
4. Open **Permissions**, make a **recovery code** and keep it outside the panel. It lets you back in if you lose the password.

📖 **[docs/INSTALL.md](docs/INSTALL.md)** explains every step: what the install code is for, installing by hand or with Git, getting updates from GitHub, and the webhook.

> **PHP version:** HallKeeper is built for and runs on PHP 8.2. Other PHP versions have not been tested.

## 🌍 Languages

The panel speaks **English** (default) and **Turkish**. Anyone, including guests who are not logged in, can switch from the footer or the login page; the choice is kept in a cookie. Menus, buttons, messages, dates, the 404 page and export labels follow the language, while user-entered data (names, notes, fault texts) is always shown exactly as written. The code is written in English; the Turkish option lives in `_private/src/lang_tr.php` and `lang_tr_reports.php`.

## 🛡️ Security

- **Hidden, not locked.** A page or action you have no permission for returns a plain `404 Page not found`. It is never named, and you are not sent to a login page.
- **CSRF.** Every form and AJAX POST carries a token, and the server also checks the request's origin.
- **Login rate limit.** After 5 failed logins in 15 minutes, that IP address or username is blocked. Each session is also rate limited, and known scraper user agents are refused.
- **Sessions end with the password.** After a password change every other open session of that account is signed out.
- **Private folders.** `_private/` and `sql/` are denied by `.htaccess`, dot files are denied, and directory listing is off.
- **Audited downloads.** Every export and download needs a login, and each one is written to the audit log.
- **Strict headers.** Content-Security-Policy, HSTS over HTTPS, `nosniff`, `frame-ancestors 'none'` and `no-store`.
- **No secrets in the repo.** `config.php`, `storage/` and uploads are never committed. See [KEYS.md](KEYS.md) for where keys live and how to add or remove them.

Found a vulnerability? Please report it privately: [SECURITY.md](SECURITY.md).

## 🔄 Updates & rollback

Updates are applied from inside the panel, on the owner's terms:

- 👑 **Owner only, unless you share it.** The owner can let someone see the `Versions` page, see the backups, go back to an older version or apply updates, each with its own checkmark. For everyone else the page is a plain 404.
- 📥 **Fetch, never auto-apply.** A GitHub webhook makes the server fetch right after each push (cron every 5 minutes as a fallback), with a **read-only deploy key**, and stores new versions as pending.
- ✅ **You approve.** Each version shows its change notes and changed files before you tap **Apply**.
- 💾 **Automatic backup** of files and database before anything changes.
- ⚡ **Applied at once.** After the approval the update starts immediately.
- ⏪ **Roll back** to any of the last 20 versions.

Read the full flow in [docs/UPDATES.md](docs/UPDATES.md).

## 📚 Documentation

| Document | What it covers |
|---|---|
| [docs/INSTALL.md](docs/INSTALL.md) | Installing, updates from GitHub, the webhook and common problems |
| [docs/RESTORE.md](docs/RESTORE.md) | Nightly backups, restoring, and moving to a new host |
| [docs/CHANGELOG.md](docs/CHANGELOG.md) | What changed in each version |
| [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) | Pages, shared code and database tables |
| [docs/PERMISSIONS.md](docs/PERMISSIONS.md) | Permission modules, defaults, the owner and guests |
| [docs/UPDATES.md](docs/UPDATES.md) | How updates and rollbacks work |
| [docs/ROADMAP.md](docs/ROADMAP.md) | Ideas for what comes next |
| [KEYS.md](KEYS.md) | Where secrets live and how to rotate them |
| [SECURITY.md](SECURITY.md) | How to report a vulnerability privately |

## 🤝 Contributing

Fork or clone the repository and change it as you like, by hand or with AI tools. If you want to share an improvement, open a pull request that says what you changed and how you tested it. Never include real names, passwords, keys or other personal data.

## 📄 License

Copyright (C) 2026 kokdk. HallKeeper is free software under the [GNU Affero General Public License, version 3](LICENSE) (AGPL-3.0-only). It comes with no warranty.

You may use, change and share it. If you run a changed version on a website, you must offer its source code to the people who use that site: point the source link in the footer (`_private/src/ui.php`) to your own code.

Third-party parts: [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).

<p align="center"><sub>Built for the people backstage. 🎭</sub></p>
<p align="center"><sub>Made with Claude.</sub></p>
