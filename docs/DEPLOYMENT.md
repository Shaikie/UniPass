# Deployment

The supported baseline is Docker Compose with app, nginx, MySQL, Redis, and a frontend tooling profile. Production should add dedicated queue and scheduler processes, Horizon, TLS termination, encrypted secret storage, object storage, backups, restore drills, monitoring, and an error-reporting DSN.

Before production: run migrations, seed only non-sensitive reference data, disable demo credentials, configure session cookies and CSP, enable rate limits, configure approved mail and payment adapters, verify webhook signatures, test reconciliation, and record RPO/RTO targets. The `/up` endpoint is the minimum health check.

## Database upgrade and recovery

CI rehearses a forward upgrade from the eight migrations on the original main
baseline with synthetic records in a separate database. It checks that tickets,
orders, payments and audit history survive, old student-verification records are
not assigned a tenant by inference, and a second migrate is a no-op. It is not a
backup/restore test.

Before upgrading a real installation, stop writes and background workers, take
an encrypted backup, and restore it to an isolated environment to rehearse the
exact release. Keep external payment and mail delivery disabled during the
rehearsal. Verify ledger integrity, ticket access and reconciliation on the
restored copy. Record the backup identifier and recovery time. Do not infer a
tenant for unscoped legacy verification rows; arrange operator review instead.
If an upgrade fails, keep writes paused and restore the verified backup and
matching application build. Do not rely on rolling back additive MySQL DDL to
recover historical data.
