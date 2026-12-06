# Deployment

The supported baseline is Docker Compose with app, nginx, MySQL, Redis, and a frontend tooling profile. Production should add dedicated queue and scheduler processes, Horizon, TLS termination, encrypted secret storage, object storage, backups, restore drills, monitoring, and an error-reporting DSN.

Before production: run migrations, seed only non-sensitive reference data, disable demo credentials, configure session cookies and CSP, enable rate limits, configure approved mail and payment adapters, verify webhook signatures, test reconciliation, and record RPO/RTO targets. The `/up` endpoint is the minimum health check.
