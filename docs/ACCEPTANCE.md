# UniPass release gates

This branch is a **sandbox release candidate**. Real-provider credentials alone do not make it production-ready. This checklist distinguishes code from verified acceptance. See [implementation coverage](IMPLEMENTATION_STATUS.md) and [go-live requirements](EXTERNAL_REQUIREMENTS.md).

| Gate | Implemented or verified | Still required |
| --- | --- | --- |
| Foundation | Hierarchical institutions, tenant memberships, scoped staff access and term expiry/revocation, append-only audit trail, Compose configuration, baseline-free Larastan level 8 across all application code; PHP 8.3/MySQL 8 migration, application smoke checks and synthetic existing-data upgrade verified on GitHub | Complete Kiswahili parity; production-like backup, restore and release environment validation |
| Student and staff access | Session login, registration, password reset and email verification flow, manual membership review, scoped workspaces and two-step verification required for production staff, opt-in Google account linking; verified membership invitations, suspension and reactivation; verified nonmembers can buy only for public events that explicitly opted in before publication, with no member access; private login history, sign-out of other devices, encrypted student registration numbers and optional academic details, and plan-gated tenant branding | Live Google credentials and provider validation; institution-approved policy and registry integration |
| Events and contributions | Event/category management and publish controls, eligible public/member discovery, independent event moderation, member announcements, guarded status transitions, private cover storage, audited campaign editing, independent publication approval and exclusive EAT deadlines, sandbox contributions, pledges/installments and opt-in capped monthly sandbox automation; organizer aggregates separate confirmed net receipts from processing and unpaid voluntary installments, plus consent-based paid/partial/outstanding lists for fixed campaigns | Live recurring provider mandates |
| Tickets and seating | Checkout, QR wallet and private downloadable admission PDF, reservations, assigned-seat checkout with reusable tenant venue layouts, separate refund approval and reversals; Chromium checkout/replay and the last-ticket / double-admission race and 200-buyer inventory check verified on MySQL; QR-reissuing transfers, general-admission group waitlist claims, and single and adjacent group FIFO claims for assigned seating with explicit row coordinates, installable offline scanner with encrypted reloadable queue, promo codes, organizer sales windows (EAT) and student availability labels | Production-deployment load validation; production ticket email |
| Payments and accounting | Sandbox-only gateway, amount/key-bound simulated confirmation, idempotent checkout/refund flow, double entry, immutable ledger and a nightly integrity check, signed sandbox contribution and ticket events with success, failure, expiry and replay; pending ticket inventory, assigned-seat holds, and late-payment review; tenant fee rules and total shown before checkout; read-only internal checkout/payment consistency check; MySQL duplicate callback/expiry race; late-payment review with independent sandbox compensation; keyless statement comparison with row-level discrepancies, scoped fee overrides, and independently approved partial refunds for one-time contributions and scheduled sandbox installments (partial refunds do not reopen an installment), plus reconciled sandbox settlement posting for checkout, marketplace and newly posted institution invoices with independent approval, separately posted simulated checkout provider fees, and selected unused-ticket refunds for single-category multi-ticket sandbox orders | Live-provider mapping and posting, live provider fee allocation policy, broader selected-ticket refund eligibility beyond single-category orders, verified live integration |
| Reporting | Tenant-scoped event attendance, finance totals (including two-stage expense approvals counted once on final approval) and CSV, PDF and XLSX with date range; printable attendance certificates and buyer-only PDF sandbox receipts, scoped platform and event analytics, logged local receipts and security notices | Production email delivery and extended reporting |
| Institution lifecycle and expansion | Parent/child provisioning, seat entitlements, reviewed onboarding, sandbox plan invoices, position-based succession, partner public feed and signed outbound webhook outbox, sandbox marketplace checkout and independent refunds | Live vendor payout, live recurring billing, and partner activation/verification |
| Launch | Explicitly disabled live payments, no external secrets committed, secure response defaults, account data export and reversible erasure review | Provider choice/contract and test keys, SMTP and approved sender, any identity/SMS/push credentials, institutional approval, TLS/production deploy, backup drills and live operational sign-off |

The English/Kiswahili switch covers public and student flows, the offline scanner, staff access, leadership term administration, formal handovers, campus marketplace, organizer workspace forms, and organization reporting, event analytics, institution onboarding and billing, contribution schedules, and platform commission screens. Organization report downloads and common server validation messages also follow the selection. The finance ledger translates system-generated labels for display without changing posted records. Server validation and domain messages for ticketing, check-in, contributions, refunds, settlements, invitations, sign-in and staff workflows use the same setting. Core inbox and logged mandatory notice templates and promo checkout explanations are localized. Provider-supplied notices, a full catalog review and real Android/browser accessibility validation remain launch checks.

### Verification evidence

- [MySQL 8 CI for the integrated pilot](https://github.com/Shaikie/UniPass/actions/runs/49372276182) passed Composer validation and install, audit, migrations/seed, Pest, PHPStan, Pint, TypeScript, Vite and HTTP smoke tests.
- [MySQL 8 CI for date-filtered reporting](https://github.com/Shaikie/UniPass/actions/runs/49372961766) passed the same gates.
- The local PHP/SQLite suite and two Chromium browser journeys also passed during implementation. SQLite is not proof of MySQL lock behavior. Use the [current PR](https://github.com/Shaikie/UniPass/pull/14) to find the exact latest verified SHA and the new browser/concurrency workflow.
- Do not merge on the strength of historical checks if the exact current head is red or still running. Do not mark this as production-ready until the applicable gaps above are closed.

The [gateway and integrity CI run](https://github.com/Shaikie/UniPass/actions/runs/49374429516) passed 30 Pest tests and all 3 Chromium checks, including simultaneous last-ticket checkout and duplicate admission on MySQL 8. This does not replace the separate 200-buyer/load gate.

The [Google/MFA candidate run](https://github.com/Shaikie/UniPass/actions/runs/49376882307) passed 37 Pest tests and 3 Chromium tests. The load step recorded 200 buyers across 16 workers, 50 sales, 150 sold-out responses, and matching totals of 50 tickets and payments (355 ms p95 in the checkout domain, excluding network). It does not replace a production HTTP load and monitoring drill.

The [combined parallel release run](https://github.com/Shaikie/UniPass/actions/runs/49515432793) passed MySQL 8 and Chromium at `10ae911`, including browser acceptance for the encrypted offline scanner and report downloads, the synthetic upgrade and restore drills, and the Redis runtime rehearsal.

The [assigned-seat race](https://github.com/Shaikie/UniPass/actions/runs/49518438080) passed: two authenticated buyers selected the same seat, only one received a ticket, and the other seat stayed available. [Sales-window CI](https://github.com/Shaikie/UniPass/actions/runs/49518957497) also passed on MySQL and Chromium, including the EAT settings and student availability journey.

The HTTP capacity smoke test is separate from the direct domain benchmark. It uses 200 distinct authenticated clients, a localhost-only disposable MySQL service, Redis, and 50 tickets. The gate requires exact totals, 150 sold-out responses, no unexpected statuses, and p95 below 5 seconds on the CI runner. The [verified CI run](https://github.com/Shaikie/UniPass/actions/runs/49539801215) yielded 50 successful purchases and 150 sold-out responses, with exactly 50 tickets and 50 confirmed payments at 1,099 ms p95 HTTP response time. Passing it does not establish production throughput; verify the real deployment and network separately.

## Keyless code merge versus live operation

Do not require live credentials to merge a verified keyless release, and do not
treat the merge as deployment. Keep provider, notification and webhook
activation disabled until appropriate credentials, an approved service and
testing are in place. Synthetic MySQL restore and Redis worker/scheduler
rehearsals are part of CI. They do not prove real-data restoration or production
operational readiness. CI runs Larastan level 8 across the entire `app/`
directory through `phpstan.neon`, without an error baseline or ignore list.

Adjacent group seating passed the [MySQL and Chromium sandbox suite](https://github.com/Shaikie/UniPass/actions/runs/49796252631) at `d11480a`. A dedicated MySQL race now checks the first queued group against a second group and a direct seat hold; the upgrade rehearsal also exercises a pending payment with legacy scalar seat metadata.

The [reusable venue layout candidate](https://github.com/Shaikie/UniPass/actions/runs/49808607476) passed MySQL, Chromium, the concurrent three-way group claim, and the legacy pending-seat confirmation upgrade rehearsal at `96338ec`.

The [wallet PDF candidate](https://github.com/Shaikie/UniPass/actions/runs/49820522066) passed MySQL and Chromium at `627cd3c`, including the authenticated ticket download and scanner workflow. As an independent local check, rendering that PDF and decoding its QR produced the same wallet credential.

The [two-stage expense release candidate](https://github.com/Shaikie/UniPass/actions/runs/49846294153) passed the full MySQL and Chromium suite and the fresh Docker Compose job at `e664ebe`, including non-root MySQL trigger migration, Nginx/PHP-FPM, a scheduler-to-worker heartbeat, and sandbox purchase, PDF download, and one-time scanner admission.

The [encrypted registration release candidate](https://github.com/Shaikie/UniPass/actions/runs/49860086891) passed the baseline upgrade and legacy registration decryption, MySQL/Pest, Chromium branding and private academic profile flows, and a fresh Docker Compose rehearsal.

## Merge checklist for the keyless release

- [ ] Verify the exact candidate commit passes both Foundation CI jobs (MySQL/Chromium and fresh Docker Compose). The synthetic backup/restore, worker heartbeat, prior installed-state upgrade, checkout load and four independent ticket races must remain green.
- [ ] Verify the combined branch still contains the scanner authorization, student portal and public listing changes from PRs #5, #11 and #13, with no stale base or merge conflict.
- [ ] After the merge, confirm the merge commit is the head of `main` and rerun exact-head CI. Record any environment-only validation in the deployment checklist instead of calling the sandbox a live launch.

Real provider choice, external delivery, load on the actual infrastructure,
device compatibility, institutional sign-off and production backups remain
separate launch gates. None is activated by merging. Ticket orders currently
use a single category, so selected refunds are verified within that order type.
