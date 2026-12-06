# Local runbook

1. Copy `.env.example` to `.env` and set database credentials.
2. Run `docker compose up -d mysql redis`.
3. Install PHP dependencies with `docker compose run --rm app composer install`.
4. Generate a key with `docker compose run --rm app php artisan key:generate`.
5. Run `docker compose run --rm app php artisan migrate --seed`.
6. Build the frontend with `docker compose run --rm frontend npm install` and `docker compose run --rm frontend npm run build`.
7. Start the application with `docker compose up -d app nginx` and open `http://localhost:8080`.
8. Demo account: `demo@unipass.test` / `ChangeMe123!`; change it before any shared deployment.
9. Run `docker compose run --rm app vendor/bin/pest`, `vendor/bin/phpstan analyse`, and `vendor/bin/pint --test`.

The sandbox used for this implementation did not include PHP, Composer, or Docker, so runtime verification must be performed on a machine with the documented toolchain.
