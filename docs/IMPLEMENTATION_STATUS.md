# UniPass implementation status

> This is the original pilot inventory. For the current combined release and its remaining gates, use [ACCEPTANCE.md](ACCEPTANCE.md).

The development branch combines the student portal, event visibility and scanner authorization work. It delivers a sandbox workflow, not a live launch.

| Area | Pilot scope | Launch or roadmap gap |
| --- | --- | --- |
| Accounts and membership | Registration, session login, logged email verification and reset links, scoped manual membership review and two-step verification | Live email, Google account credentials and validation, institutional identity source, membership operations UI |
| Events and campaigns | Public and members-only discovery, event and category setup, numbered seating, organizer publish controls, contribution campaigns | Private invitations, moderation, reusable visual seat maps and larger event ops |
| Ticketing | General admission holds; assigned-seat checkout; QR wallet; one-time online check-in; whole-order unused-ticket refund requests with separate approval | Offline check-in, large-load acceptance tests, ticket transfer |
| Finance | Sandbox contribution and ticket records, ledger and refund reversal, separate expense and refund decisions | Live provider, real settlement, reconciliation, PDF and Excel reports |
| Leadership and notices | Tenant-scoped handover, staff assignment and revocation, leadership term UI, in-app notices | Position-specific appointment rules, automated appointment transitions, email/SMS/push notice adapters |
| Operations | Local Compose runbook and MySQL CI configuration | Live deployment, backups, monitoring, campus onboarding and operational acceptance |
| Later product work | Institution provisioning, staff seat entitlements, date-filtered reporting, CSV exports, attendance certificates, the partner public-event feed and moderated marketplace pickup reservations | Vendor marketplace, subscription billing, additional analytics and partner outbound webhooks |

Tests cover public listing visibility, tenant/scanner boundaries, membership review, general admission checkout, seat allocation, online check-in, sandbox refund and contribution paths, and password reset. Use the linked CI result rather than assuming that a checked-in workflow has passed. SQLite does not establish MySQL lock or concurrency behavior.
