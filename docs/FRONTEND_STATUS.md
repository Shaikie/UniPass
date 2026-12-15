# Pilot interface status

The integrated student portal includes real membership and order data, notifications and the dedicated wallet. Public listings support sandbox transactions. Role-based workspaces cover organizer actions, seat setup, online scan, finance, handover and membership decisions.

Run `npm run typecheck` and `npm run build`. Browser acceptance should exercise login, a complete checkout, code display, check-in, and a failed repeat at both phone and desktop sizes. Photo-based QR reading needs browser BarcodeDetector support; gate staff can always paste the full ticket code instead.

### Provisional offline gate check-in
Authorized gate staff can prepare an event before losing connectivity. The
open tab retains a bounded list of ticket fingerprints and a 30-minute,
session-bound grant. It holds the scan queue in memory only; do not close
or reload the page before syncing. A provisional match is not a final
admission result. On reconnect, sync each batch and review any conflicts.
Only the first server-accepted scan wins, regardless of device clock;
expired, revoked or duplicate tickets remain non-admitting on the server.
An installable PWA shell and reload-resilient local queue are not included.
