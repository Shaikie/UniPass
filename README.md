# UniPass

UniPass is a multi-tenant campus platform for events, digital tickets, contributions, payments, and auditable finance. The first pilot tenant is CoICT at the University of Dar es Salaam.

## Current build

The repository contains the Phase 0 foundation plus an MVP vertical slice: organization-aware tenancy, term-aware authorization primitives, demo seed data, public event and campaign discovery, authenticated student dashboard routes, transactional ticket purchase with a deterministic sandbox gateway, idempotency, integer-money fee calculation, anti-replay check-in, audit recording, and Docker/CI configuration.

This is not connected to a live payment provider. Do not use the sandbox gateway for real funds.

## Local setup

See [docs/RUNBOOK.md](docs/RUNBOOK.md). In short:

```bash
cp .env.example .env
docker compose up -d mysql redis
docker compose run --rm app composer install
docker compose run --rm app php artisan key:generate
docker compose run --rm app php artisan migrate --seed
docker compose run --rm frontend npm install
docker compose run --rm frontend npm run build
docker compose up -d app nginx
```

Open <http://localhost:8080>. The seeded demo account is `demo@unipass.test` / `ChangeMe123!`; change it before sharing the environment.

## Verification

```bash
docker compose run --rm app vendor/bin/pest
docker compose run --rm app vendor/bin/phpstan analyse
docker compose run --rm app vendor/bin/pint --test
```

The sandbox used for this implementation did not have PHP, Composer, or Docker installed, so those commands must be run on a machine with the documented toolchain.
