# Foundation and delivery status

The foundation branch has been integrated and extended with public event/campaign discovery, login and registration pages, demo CoICT seed data, transactional ticket purchase, deterministic sandbox payment confirmation, idempotency, integer-money fee calculation, balanced ledger posting, anti-replay check-in, audit recording, and authenticated student dashboard routes.

The later-phase migration adds additive structures for reservations, assigned seating, refunds, expenses and approvals, settlements, handovers, notifications, documents, subscriptions, plans, and usage metrics. Real payment-provider adapters, MFA/OAuth configuration, offline scanner synchronization, PDF/XLSX export, and full browser/concurrency test execution remain deployment gates rather than silently mocked behavior.

The current sandbox has no PHP, Composer, or Docker runtime, so local Laravel migrations and PHP tests must be run using the commands in `docs/RUNBOOK.md` before production deployment.
