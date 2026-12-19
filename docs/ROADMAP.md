# Roadmap

These are ideas, not promises. The order may change.

- **Finish the audit trail of updates.** Requests to apply or roll back a version are already logged; fetches and results should be too.
- **Weekly report templates.** Prefill the Monday plan from the week's program, and the Friday summary from that week's incidents and events.
- **More tests.** Move the local shell smoke tests into a repeatable suite that covers permissions (including the guest and 404 rules), CSRF, the Excel import and the exports.
- **Database rollback helper.** A guided way to restore the database backup taken before a version, alongside the rollback of files.
- **More phone notifications.** Report requests already send one; the same could be added for critical incidents.
- **Clean up old release files.** Keep zip bundles and other build files out of the web root.
- **Accessibility pass.** Check keyboard use and contrast on the new mobile dock and on the incident list view.
