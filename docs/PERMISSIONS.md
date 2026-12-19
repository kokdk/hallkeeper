# Permissions

All permission logic lives in `_private/src/bootstrap.php`. Every page and every action asks `can(module, action)` on the server. A page you may not see returns a plain 404, so whether it exists is never revealed.

## Modules and actions (`PERM_MODULES`)

| Module | Page / meaning | Actions |
|---|---|---|
| `program` | program and calendar | view, add, edit, del |
| `rooms` | rooms and halls | add, edit, del |
| `incidents` | incidents (faults) | view, add, edit, del |
| `reports` | room event reports | view, add, edit (edit = approve or reject), direct (gets reports without approval) |
| `weekly` | weekly reports | view, add, edit, del |
| `notes` | room notes | view, add, edit, del |
| `zimmet` (name kept from earlier versions, it is stored in the database) | inventory (equipment assignment) | view, add, edit, del |
| `users` | users | view, add, edit, del |
| `audit` | audit log | view |
| `logs` | system logs | view |
| `webdav` | WebDAV | view |
| `passkey` | passkey sign-in (add passkeys, sign in with one) | use |
| `versions` | Versions page | view, backup (see and download the backups), restore (go back to an older version), apply (apply updates) |

To add a new section, add one line to `PERM_MODULES`. The Permissions page picks it up by itself. If a module has a `view` action, add, edit and delete are refused unless the user can also view it.

## Role defaults (`perm_default`)

There are two roles, `admin` and `editor`. A permission not listed in the code's default table is **allowed** for both roles.

| Permission | admin | editor |
|---|---|---|
| program.* | yes | yes |
| rooms.add / edit / del | only if no owner account is configured | no |
| incidents.view / add / edit | yes | yes |
| incidents.del | no | no |
| reports.view / add | yes | yes |
| reports.edit | yes | no |
| weekly.view | yes | yes |
| weekly.add / edit / del | yes | no |
| notes.view / add / edit, zimmet.view / add / edit | no | yes |
| notes.del, zimmet.del | no | no |
| users.* | yes | no |
| audit.view | no | no |
| logs.view, webdav.view | yes | no |
| passkey.use | yes | yes (the site-wide switch must also be on) |
| reports.direct | no | no |
| versions.view / backup / restore / apply | no | no |

`versions.backup` opens the full database to that person. Give it only to someone you fully trust.

## Report approval

The owner decides on the Permissions page, under **Site settings**:

- **Report approval on** (default): a requested report waits until someone with `reports.edit` approves it and sets the Excel password.
- **Report approval off:** everyone with `reports.add` gets the report at once.

With approval on, `reports.direct` lets one person through. A report made without approval gets a random 12-character password. The person who asked sees the password of their own reports; administrators and people who can approve see all of them. A person whose request was rejected is told only that it could not be prepared; the reason is shown to administrators and approvers.

## Phone notifications

People with `reports.edit` can turn on a notification for new report requests, from the bar on top of the pages or from their profile. The browser asks for permission only after they tap the button. On an iPhone or iPad (iOS 16.4 or later) the site must first be added to the Home Screen and opened from there.

The message itself is empty and the phone shows a fixed text, so no name or hall leaves the site. Someone who loses `reports.edit`, or whose account is closed, gets no more notifications. The owner can turn the feature off for the whole site under **Site settings**. The server must be able to reach the browser makers' push services (Apple, Google, Mozilla, Microsoft) over HTTPS.

## Owner account

On a fresh install the owner is the account named in `config.php` as `room_manager`. From the first hand-over, recovery or rename on, the panel keeps the owner itself (the `owner_uid` row in `settings`) and ignores `room_manager`. There is always exactly one owner, with the `admin` role. The owner:

- passes every permission check, and those permissions cannot be turned off
- is the only account that sees `Permissions`, `Deleted` (the deleted-items bin) and record numbers, and the only one that can give someone a `versions` permission
- cannot be edited by other admins. A non-admin cannot create or edit admin accounts.

### Hand over the ownership

Permissions page → **Hand over the ownership**. Choose an active administrator, type their username and enter your own password. They see the offer on every page and accept it with their password, or decline. Until then nothing changes and you can withdraw; an offer ends after 7 days.

After the hand-over you are a normal administrator, your recovery code stops working, and only the new owner can give the ownership back.

### If the owner is locked out

1. **Recovery code (no hosting access needed).** Make one on the Permissions page before you need it and keep it outside the panel. On the sign-in page open **Site owner: recover access**, enter the code and choose a new password. This also works when the account was deactivated or lost its role. Each code works once and you get a new one right away. After 5 wrong tries the page is blocked for 15 minutes.
2. **A line in `config.php` (last resort).** With access to the hosting account, add this line to `_private/config.php`:
   ```php
   'owner_recovery' => 'username',
   ```
   Open the sign-in page once: that account is now the owner, active and an administrator. If you also forgot its password, open **Site owner: recover access** and enter the `setup_key` from the same file as the code. **Remove the line afterwards.** While it is there, the ownership cannot be handed over.

## Guests (not logged in)

`GUEST_MODULES` lists the only modules that can be opened to guests: `program`, `incidents` and `weekly`. Guests can only view them. The owner ticks which of these guests see in the guest box on the Permissions page, and the choice is stored in the `guest_access` table. By default only the calendar (`program`) is open. Downloads, exports and uploads always need a login.

## How overrides are stored

The `user_permissions` table has the columns (`user_id`, `perm`, `allowed`), with `perm` written like `incidents.del`.

- Only **differences from the role default** are saved. When a checkmark is set back to the default, its row is deleted.
- If a default changes in a later version, users without an override follow the new default.
- When a user is deleted, their override rows are deleted too (`ON DELETE CASCADE`).
