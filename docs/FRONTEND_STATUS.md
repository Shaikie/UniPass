# Pilot interface status

The integrated student portal includes real membership and order data, notifications and the dedicated wallet. Public listings support sandbox transactions. Role-based workspaces cover organizer actions, seat setup, online scan, finance, handover and membership decisions.

Run `npm run typecheck` and `npm run build`. Browser acceptance should exercise login, a complete checkout, code display, check-in, and a failed repeat at both phone and desktop sizes. Photo-based QR reading needs browser BarcodeDetector support; gate staff can always paste the full ticket code instead.

### Provisional offline gate check-in
From an authorized workspace open the installable gate scanner on HTTPS (or
localhost for tests). Only its static shell is cached. No staff workspace,
authenticated response, session cookie or JSON API is stored by its service
worker. Prepare the event online; the ticket list carries fingerprints only.
Save the local queue with a unique offline passphrase of at least 16
characters. The passphrase is not saved. AES-GCM ciphertext can survive a
browser reload and be unlocked with that passphrase until the reconciliation
deadline. The grant is bound to the signed-in account and session; losing that
session prevents synchronization. Serve at most one active scanner tab per
profile. Discard scanner data on shared devices after syncing or recover and
discard without the passphrase if needed. The app clears expired records when
opened again. Browser/site-data eviction can remove a pending queue.

Offline ticket matches are provisional until synced. Only the first
server-accepted scan wins; device time does not choose the winning gate.
Reconciling an expired, revoked or duplicate ticket never re-admits it.
The installable shell supports manual paste and photo QR capture where the
browser implements BarcodeDetector. It requires 30-minute renewals to admit
provisionally; reconciliation remains possible for up to eight hours in the
same session. The in-workspace scanner also has a volatile mode that requires
keeping its tab open.

### Language choice
English is the default. The English/Kiswahili selector is available on the
public site, sign-in and registration flows, and shared portal navigation.
It persists in browser storage, carries across navigation and reload, updates
the document language, and localizes East African date and amount display.
The student dashboard, wallet, sandbox checkout, fundraising checkout, and
ticket-transfer screens use the shared Kiswahili dictionary. Event names,
campus announcements, and other user-entered content are displayed as written.
The choice is local to the browser, not synced to the account. Staff workspace
forms, reports, notifications and emails, saved PDFs, and generic
server validation/errors are not comprehensively translated.

The installable scanner also includes an English/Kiswahili selector that uses
the same browser preference as the main app and works during offline reloads.
