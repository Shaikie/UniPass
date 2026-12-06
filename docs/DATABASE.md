# Database notes

MySQL 8 is the development database. Migrations create foundational users, organizations, memberships, leadership terms, audit logs, feature flags and authorization tables first; platform tables then create events, tickets, payments, contributions, check-ins, ledger accounts/transactions/entries and idempotency; later-phase tables are additive.

Tenant-owned tables include `organization_id`. Monetary columns are unsigned integer minor units and carry `currency`. Ticket inventory is updated inside a transaction after locking the category row. Payment idempotency keys are unique. Ledger transactions create one debit and one credit entry and must never be edited or deleted by application code.

Fresh installation is validated by CI with `php artisan migrate --seed --force` against MySQL 8.
