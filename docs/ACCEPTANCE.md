# UniPass release gates

This branch is a **sandbox release candidate**. Real-provider credentials alone do not make it production-ready. This checklist distinguishes code from verified acceptance. See [implementation coverage](IMPLEMENTATION_STATUS.md) and [go-live requirements](EXTERNAL_REQUIREMENTS.md).

| Gate | Implemented or verified | Still required |
| --- | --- | --- |
| Foundation | Hierarchical institutions, tenant memberships, scoped staff access and term expiry/revocation, append-only audit trail, Compose configuration; PHP 8.3/MySQL 8 migration, application smoke checks and synthetic existing-data upgrade verified on GitHub | Backup and restore using production-like data, Larastan level 8, full English/Kiswahili parity, deployment health/queue/monitoring/backup validation |
| Student and staff access | Session login, registration, password reset and email verification flow, manual membership review, scoped workspaces and two-step verification required for production staff, opt-in Google account linking | Live Google credentials and provider validation, invitations, suspension workflow, session history, institutional policies |
| Events and contributions | Event/category management and publish controls, eligible public/member discovery, campaigns with amount/deadline rules, sandbox contributions | Moderation, announcements, event lifecycle, cover images, pledge/installment and recurring collection workflows |
| Tickets and seating | Checkout, QR wallet, reservations, assigned-seat checkout, separate refund approval and reversals; Chromium checkout/replay and the last-ticket / double-admission race and 200-buyer inventory check verified on MySQL | Additional seat/expiry races, production HTTP load target, group/transfer/waitlist, sales-window UX and receipts, scanner camera/PWA/offline conflict reconciliation |
| Payments and accounting | Sandbox-only gateway, amount/key-bound simulated confirmation, idempotent checkout/refund flow, double entry, immutable ledger and a nightly integrity check, signed sandbox contribution events with success, failure, expiry and replay; tenant fee rules and total shown before checkout; read-only internal checkout/payment consistency check | Ticket-payment callback and expiry lifecycle, operator workflow for late-payment compensation, reconciled settlements, event- or plan-specific fee overrides, provider fee accounting and refund variants, verified licensed integration, auditable live acceptance |
| Reporting | Tenant-scoped event attendance, finance totals and CSV with date range; Chromium finance CSV verified; printable attendance certificates with revoke and public-code verification | PDF/XLSX, expanded reporting and filters, receipts and platform analytics |
| Institution lifecycle and expansion | Parent/child provisioning, manual plan entitlements/writable staff terms and seat limits, audited handover records and a tenant-scoped read-only public-event partner API, moderated vendor and event add-on reservations | Onboarding UI, positions, complete succession workflow, paid marketplace checkout and settlement, subscription billing, partner webhook subscriptions and delivery |
| Launch | Explicitly disabled live payments, no external secrets committed | Provider choice/contract and test keys, SMTP and approved sender, any identity/SMS/push credentials, institutional approval, TLS/production deploy, backup drills and live operational sign-off |

### Verification evidence

- [MySQL 8 CI for the integrated pilot](https://github.com/Shaikie/UniPass/actions/runs/49372276182) passed Composer validation and install, audit, migrations/seed, Pest, PHPStan, Pint, TypeScript, Vite and HTTP smoke tests.
- [MySQL 8 CI for date-filtered reporting](https://github.com/Shaikie/UniPass/actions/runs/49372961766) passed the same gates.
- The local PHP/SQLite suite and two Chromium browser journeys also passed during implementation. SQLite is not proof of MySQL lock behavior. Use the [current PR](https://github.com/Shaikie/UniPass/pull/14) to find the exact latest verified SHA and the new browser/concurrency workflow.
- Do not merge on the strength of historical checks if the exact current head is red or still running. Do not mark this as production-ready until the applicable gaps above are closed.

The [gateway and integrity CI run](https://github.com/Shaikie/UniPass/actions/runs/49374429516) passed 30 Pest tests and all 3 Chromium checks, including simultaneous last-ticket checkout and duplicate admission on MySQL 8. This does not replace the separate 200-buyer/load gate.

The [Google/MFA candidate run](https://github.com/Shaikie/UniPass/actions/runs/49376882307) passed 37 Pest tests and 3 Chromium tests. The load step recorded 200 buyers across 16 workers, 50 sales, 150 sold-out responses, and matching totals of 50 tickets and payments (355 ms p95 in the checkout domain, excluding network). It does not replace a production HTTP load and monitoring drill.
