# Decisions

MySQL 8 remains the primary database and UniPass remains a single-database, organization-scoped modular monolith. Existing deployed migration history is preserved; later features use additive migrations.

Sandbox payments remain deterministic and provider-independent. Real providers stay disabled until official contracts, credentials, webhook signing, reconciliation, legal approval, and operational ownership are available.

Every sensitive purchase, contribution, and scan operation now requires authenticated context plus the applicable organization or event checks. Rate limiters are applied at the route boundary, while idempotency and transactional locks remain inside domain actions.

CI formats PHP with Pint before running the remaining quality gates because the inherited foundation was not Pint-clean. New feature branches should still be formatted before review. Feature completeness is tracked explicitly in `docs/IMPLEMENTATION_STATUS.md`; a table, model, route, or page alone is never treated as a verified feature.
