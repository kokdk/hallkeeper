# Permissions

All permission logic lives in `_private/src/bootstrap.php`. Every page and every action asks `can(module, action)` on the server. A page you may not see returns a plain 404, so whether it exists is never revealed.

## Modules and actions (`PERM_MODULES`)

| Module | Page / meaning | Actions |
|---|---|---|
| `program` | program and calendar | view, add, edit, del |
| `rooms` | rooms and halls | add, edit, del |
| `incidents` | incidents (faults) | view, add, edit, del |
| `reports` | room event reports | view, add, edit (edit = approve or reject) |
| `weekly` | weekly reports | view, add, edit, del |
| `notes` | room notes | view, add, edit, del |
| `zimmet` (name kept from earlier versions, it is stored in the database) | inventory (equipment assignment) | view, add, edit, del |
| `users` | users | view, add, edit, del |
| `audit` | audit log | view |
| `logs` | system logs | view |
| `webdav` | WebDAV | view |
| `passkey` | passkey sign-in (add passkeys, sign in with one) | use |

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

## Owner account

The owner account is named in `config.php` as `room_manager`, and it must have the `admin` role. The owner:

- passes every permission check, and those permissions cannot be turned off
- is the only account that sees `Permissions`, `Deleted` (the deleted-items bin), `Versions` (from v12) and record numbers
- cannot be edited by other admins. A non-admin cannot create or edit admin accounts.

## Guests (not logged in)

`GUEST_MODULES` lists the only modules that can be opened to guests: `program`, `incidents` and `weekly`. Guests can only view them. The owner ticks which of these guests see in the guest box on the Permissions page, and the choice is stored in the `guest_access` table. By default only the calendar (`program`) is open. Downloads, exports and uploads always need a login.

## How overrides are stored

The `user_permissions` table has the columns (`user_id`, `perm`, `allowed`), with `perm` written like `incidents.del`.

- Only **differences from the role default** are saved. When a checkmark is set back to the default, its row is deleted.
- If a default changes in a later version, users without an override follow the new default.
- When a user is deleted, their override rows are deleted too (`ON DELETE CASCADE`).
