# UniPass

Phase 0 initial implementation; not production ready.

Run `cp .env.example .env`, `docker compose up -d mysql redis`, `docker compose run --rm app composer install`, `docker compose run --rm app php artisan key:generate`, `docker compose run --rm app php artisan migrate --seed`, `docker compose run --rm frontend npm install`, `docker compose run --rm frontend npm run build`, then `docker compose up -d app nginx`. Open http://localhost:8080. Run `docker compose run --rm app vendor/bin/pest` for initial unit tests. Setup is unverified. See docs/SECURITY.md.
