# Account privacy and retention

Users can download their own data and request or withdraw an account deletion
review from **Privacy and data**. Both actions require the current password.
Exports are streamed as private, no-store JSON. They exclude credentials, QR
identifiers and secrets, payment references and provider data, staff notes,
session metadata, and anyone else's records. Users should store downloads
privately; UniPass does not retain export copies.

Student registration numbers are encrypted in storage and visible only to the
account owner and authorized reviewers of that request. The upgrade replaces
legacy plaintext in active rows; older backups still require protected access
and retirement under the retention schedule. Do not change the application key
during migration.

Optional programme and year of study are owner-only, encrypted in storage with
the application key, and included in the authenticated export. They do not
alter approved membership or registration evidence. A user can clear them in
**Academic profile** without requesting account deletion. Keep the application
key in protected backups and never rotate it without rehearsing data recovery.

An authorized privacy operator with shell access records an approval or
rejection using:

```sh
php artisan unipass:privacy-review <request-id> approved
php artisan unipass:privacy-review <request-id> rejected
```

The request ID is visible on the account's privacy page and available to
operators in `account_erasure_requests` without inspecting unrelated records.
Store proof of identity checks and handling decisions in the institution's
restricted case system, not in code, CLI history, or public issue trackers.
Approval is a review status, not permission for an automated purge. No user,
role, or ledger record is deleted by either command. Users may withdraw an
approved or pending request before a separately authorized fulfillment.
Review and withdrawal use row locking and are audited.

Before handling a request, use the institution's approved retention schedule,
check outstanding orders and refunds, and preserve any records under hold.
Classify records by purpose:

- Account profile and student verification: keep only what membership requires;
  review outdated evidence for redaction after affiliation ends.
- Sessions, access tokens and private operational metadata: retain only for the
  institution's security/support window; revoke access separately when authorized.
- Orders, payment/refund records, ledger and audit entries: keep under the
  institution's finance/security schedule and any active hold. Never rewrite
  immutable records for this workflow. Restrict access and unlink optional
  profile data only via a separately reviewed, authorized procedure.
- Backups: encryption and restricted access; expire using the backup schedule.
  Reapply authorized redactions before making a restored copy accessible.

The institution must publish actual retention periods and assign reviewers
before live launch. This workflow does not enact deletion or set legal deadlines.
