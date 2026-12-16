# UniPass

UniPass is a multi-organization campus platform for events, digital ticketing and student contributions. The development pilot is seeded for CoICT at the University of Dar es Salaam.

## Run the sandbox pilot

Use PHP 8.3+, Node 22 and MySQL 8 through Docker Compose.

```sh
cp -n .env.example .env
export LOCAL_UID="$(id -u)" LOCAL_GID="$(id -g)"
docker compose up -d mysql redis
docker compose run --rm app composer install --no-interaction
# Run key:generate only on first setup when APP_KEY is empty.
docker compose run --rm app php artisan key:generate
docker compose run --rm app php artisan migrate --seed
docker compose run --rm frontend npm ci
docker compose run --rm frontend npm run build
docker compose up -d app nginx
```

Open <http://localhost:8080>. The app binds that port to localhost. See the [local runbook](docs/RUNBOOK.md) for an existing checkout and Fedora troubleshooting. Use the same application key once tickets have been issued.

### Local demo accounts

With `APP_ENV=local` and `UNIPASS_DEMO_SEED=true`, the seeded accounts below use the password `ChangeMe123!`. These accounts are for the isolated sandbox only.

| Account | Demo workflow |
| --- | --- |
| `demo@unipass.test` | Browse, reserve or buy a ticket, open the QR wallet, request a refund, contribute |
| `organizer@unipass.test` | Set up and publish events, categories and campaigns, create a handover |
| `scanner@unipass.test` | Check in valid tickets at an authorized event |
| `guest@unipass.test` | Verified sandbox guest; can only buy from public events that allow guests |
| `finance@unipass.test` | Request expenses and view sandbox ledger entries |
| `approver@unipass.test` | Give the first independent expense approval |
| `final-approver@unipass.test` | Give the second independent decision on a new expense |
| `reviewer@unipass.test` | Review student membership requests |
| `administrator@unipass.test` | Create leadership terms and grant or revoke time-limited staff roles |

## Where to go next

- [Pilot walkthrough](docs/USER_GUIDE.md)
- [Coverage and items still open](docs/IMPLEMENTATION_STATUS.md)
- [Integration and go-live requirements](docs/EXTERNAL_REQUIREMENTS.md)

**Do not use the development pilot for real funds or real student records.** Checkout is sandbox-only; a configured real provider and live deployment are separate work. No production secrets are included.
