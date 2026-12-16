# Decisions

MySQL 8 remains the primary database and UniPass remains a single-database, organization-scoped modular monolith. Existing deployed migration history is preserved; later features use additive migrations.

Sandbox payments remain deterministic and provider-independent. Real providers stay disabled until official contracts, credentials, webhook signing, reconciliation, legal approval, and operational ownership are available.

Every sensitive purchase, contribution, and scan operation now requires authenticated context plus the applicable organization or event checks. Rate limiters are applied at the route boundary, while idempotency and transactional locks remain inside domain actions.

CI formats PHP with Pint before running the remaining quality gates because the inherited foundation was not Pint-clean. New feature branches should still be formatted before review. Feature completeness is tracked explicitly in `docs/IMPLEMENTATION_STATUS.md`; a table, model, route, or page alone is never treated as a verified feature.

## Guest admissions

A guest is an ordinary email-verified account with no membership in the event organization. Guest checkout is off by default and can be enabled by an organizer on a **public draft**; the setting is fixed when it leaves draft. Verification, public visibility, an active organization, normal sales and inventory rules, and existing payment confirmation all still apply. A suspended or pending member cannot fall back to guest access for that organization. Buying a ticket does not enroll a guest, unlock a workspace, grant access to member announcements or make them eligible for a member waitlist. A previously issued ticket remains subject to the normal gate, refund and transfer rules. This design collects no separate student information from guests.
