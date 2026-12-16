# Deployment

The local sandbox uses Docker Compose with app, nginx, MySQL, Redis, and a frontend tooling profile. Do not deploy the bundled sandbox database service in production. Production should use separately managed MySQL and add dedicated queue and scheduler processes, Horizon, TLS termination, encrypted secret storage, object storage, backups, restore drills, monitoring, and an error-reporting DSN.

Before production: run migrations, seed only non-sensitive reference data, disable demo credentials, configure session cookies and CSP, enable rate limits, configure approved mail and payment adapters, verify webhook signatures, test reconciliation, and record RPO/RTO targets. The `/up` endpoint is the minimum health check.

## Database upgrade and recovery

CI rehearses a forward upgrade from the eight migrations on the original main
baseline with synthetic records in a separate database. It checks that tickets,
orders, payments and audit history survive, old student-verification records are
not assigned a tenant by inference, and a second migrate is a no-op. This is separate
from the MySQL backup and restore rehearsal below.

Before upgrading a real installation, stop writes and background workers, take
an encrypted backup, and restore it to an isolated environment to rehearse the
exact release. Keep external payment and mail delivery disabled during the
rehearsal. Verify ledger integrity, ticket access and reconciliation on the
restored copy. Record the backup identifier and recovery time. Do not infer a
tenant for unscoped legacy verification rows; arrange operator review instead.
If an upgrade fails, keep writes paused and restore the verified backup and
matching application build. Do not rely on rolling back additive MySQL DDL to
recover historical data.


The local Compose MySQL disables binary logging only to let the non-root sandbox account run trigger migrations. In production, retain binary logging and point-in-time recovery. Have the DBA run the append-only trigger migrations with a dedicated authorized migration account; the runtime account must not receive server-admin or DDL privileges. Rehearse that procedure on the real production database configuration before launch. See the [MySQL binary logging and trigger rules](https://dev.mysql.com/doc/refman/8.0/en/stored-programs-logging.html).

## Sandbox-safe staging checks

- Use a separate staging database, Redis instance or prefix, app key and hostname.
  Keep live transactions, external mail and integrations off. Keep `APP_DEBUG=false` and
  `UNIPASS_DEMO_SEED=false` unless the staging tenancy is disposable and fully synthetic.
- Start the worker and scheduler with `docker compose --profile background up -d worker scheduler`.
  Use a shared Redis cache and async Redis queue (`CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`);
  do not treat a local sync queue as a worker check. Enable `UNIPASS_RUNTIME_HEARTBEAT=true`
  in app, scheduler and worker config, then restart the processes if configuration changed.
- Check `/up` for app boot and `/ready` for MySQL and configured Redis dependencies.
  Readiness deliberately returns no credentials or diagnostic detail. Restrict readiness probes
  to monitoring networks or rate-limit them at your proxy. Alert on repeated readiness failures.
- After allowing two minutes for scheduling, run `php artisan unipass:runtime-heartbeat` from
  the same app configuration (failure/nonzero exit means stale or missing schedule/queue evidence).
  Monitor queued/failed jobs separately and ship application, proxy and worker logs to controlled
  storage. Set thresholds for queue age, time-to-first-byte, exception rate and database/backups;
  connect an approved error collector only during authorized launch setup.
- Confirm only one scheduler dispatch per minute and monitor backlog even if readiness is green.
  Treat persistent worker failure or ledger inconsistencies as an incident; keep payments disabled
  and investigate before retrying. Test readiness and heartbeats under restart and dependency loss.

## Disposable MySQL backup and restore rehearsal

CI creates two fresh MySQL 8 schemas. It seeds just the source schema, completes one sandbox
checkout, takes a logical dump with triggers, validates its hash and restores it into the empty
target schema. The test compares the recovered ticket, payment, audit and ledger records;
verifies that the checkout can still produce the same QR token with the same app key; and
checks the recovered append-only triggers and ledger/payment integrity commands. It removes the
temporary databases and dump and logs the rehearsal duration. Do not use its script on live
infrastructure or reuse the disposable environment flags.

Real backups require approved encrypted storage, separate protected app-key recovery,
retention and restore access controls. Proposed initial targets (confirm with the institution):
RPO 24 hours and RTO 2 hours. Record time of last successful backup and drill, checksums and
elapsed restore time. Restore into a clean isolated environment with external sends and
payments disabled first. Obtain pre-launch sign-off on a production-like restore with these
targets; synthetic CI is not evidence of production recovery or an SLA.
