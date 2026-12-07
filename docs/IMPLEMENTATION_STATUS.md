# UniPass implementation status

Status meanings: **Verified and functional** means covered by the passing CI workflow or a deterministic local build. **Implemented but unverified** means code exists but requires a runtime test that is not represented by current automated coverage. **Partially implemented** means the core path exists but one or more acceptance requirements are missing. **Blocked by external dependency** means the internal adapter and configuration exist but real credentials or institutional information is required.

| Area | Status | Evidence / remaining work |
|---|---|---|
| Laravel/Inertia/React/Docker foundation | Verified and functional | CI boots MySQL, migrates, builds frontend, and checks `/up`. |
| Tenant context and organization memberships | Implemented but unverified | Request-scoped context and membership middleware exist; broader policy coverage is still required. |
| Term-aware RBAC | Partially implemented | Schema/query primitive exists; complete policy and UI administration remain. |
| Audit immutability | Implemented but unverified | Append-only table and recorder exist; broader event coverage remains. |
| Local registration/login/dashboard | Verified and functional | Inertia pages and session routes are covered by CI boot/build; browser flow coverage remains. |
| Email verification/password reset/MFA/Google OAuth | Partially implemented | Packages/configuration are present; flows and development mail/testing adapters remain. |
| Public event discovery | Verified and functional | Database-backed event and campaign listing is rendered by Inertia. |
| Event organizer CRUD/moderation/eligibility/search | Partially implemented | Public read path exists; authenticated organizer workflow remains. |
| Ticket categories/inventory/orders | Implemented but unverified | Transactional purchase action uses row locks, active reservation accounting, lifecycle checks and idempotency; runtime concurrency test remains. |
| Sandbox payment gateway | Implemented but unverified | Deterministic confirmation, owner refunds, and ledger reversal exist; webhook lifecycle and reconciliation remain. |
| Contributions | Implemented but unverified | Confirmed sandbox contribution and anonymous mode exist; approvals/receipts/reports remain. |
| Ledger | Implemented but unverified | Balanced posting service exists; reversal/integrity/reporting tests remain. |
| Check-in | Implemented but unverified | Transactional anti-replay scan exists; QR signing, offline sync, PWA camera and exports remain. |
| Seating/reservations/holds | Implemented but unverified | Redis-backed ticket holds, expiry job, and oversell guard exist; assigned-seat selection remains. |
| Expenses/settlements/handovers | Partially implemented | Later-phase schema exists; separation-of-duties workflows remain. |
| Notifications | Partially implemented | Preference schema exists; channels and queued delivery remain. |
| Plans/subscriptions/usage metrics | Partially implemented | Schema and pay-as-you-go seed exist; entitlement enforcement remains. |
| Marketplace/vendors | Not implemented | No domain workflow yet. |
| Analytics/certificates/public API | Not implemented | No domain workflow yet. |
| English/Swahili translations | Implemented but unverified | Translation files exist; all user-visible strings require review. |
| Security and privacy hardening | Partially implemented | Core constraints exist; rate limits, file security, MFA, CSP and retention tooling remain. |
| Pest/Larastan/Pint/frontend CI | Verified and functional | GitHub Actions passes on `main`; coverage depth must continue to grow. |

This document is intentionally honest: schema presence is not treated as feature completion.

## Scanner authorization increment

Scanner endpoint requires an active organization-scoped `tickets.scan` role assignment; membership alone is insufficient. Ticket lookup is restricted to the requested organization and event before recording check-in. Scanner role provisioning and database-backed authorization tests remain required; this increment is not verified until CI and functional tests pass.
