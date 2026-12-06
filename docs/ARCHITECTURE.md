# UniPass architecture

UniPass is a Laravel 12 modular monolith using Inertia, React, TypeScript, Tailwind, MySQL 8 and Redis. Domain behavior is organized under `app/Domain` and is called from thin HTTP controllers.

## Tenancy

The database is shared, and tenant-owned records carry `organization_id`. Workspace activation is request-scoped through `TenantContext`; membership must be active and the organization must be active before a workspace can be used. Authorization is fail-closed and term-aware. Organization hierarchy does not imply permission inheritance.

## Money and payments

All monetary values are integer minor units with a `currency` column. The fee engine uses basis points and half-up rounding. The sandbox gateway is deterministic and idempotency keys are unique. No wallet or custody functionality exists; payment records represent provider-confirmed transactions only.

## Modules

Identity and organizations are foundational. Events, ticketing, payments, contributions, check-in, fees, audit, and ledger schemas are included in the MVP foundation. Seating, settlements, leadership handover, provider adapters, subscriptions, marketplace, and partner APIs remain extension modules.
