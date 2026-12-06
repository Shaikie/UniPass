# API surface

The application currently exposes the following HTTP endpoints through Laravel web routes:

- `GET /api/events` — public paginated published event discovery.
- `GET /api/campaigns` — public paginated published campaign discovery.
- `POST /api/ticket-categories/{category}/purchase` — authenticated sandbox purchase; requires `quantity` and an `Idempotency-Key` header.
- `POST /api/ticket-categories/{category}/reserve` — authenticated, Redis-locked ten-minute inventory hold; requires `quantity`.
- `POST /api/campaigns/{campaign}/contribute` — authenticated sandbox contribution; requires `amount_minor` and an `Idempotency-Key` header.
- `POST /api/events/{event}/scan` — authenticated scanner operation; requires `public_id` and optionally `gate`.
- `POST /api/payments/{payment}/refund` — authenticated owner refund request; requires `amount_minor` and posts a ledger reversal.

All amounts are integer minor units. Public discovery hides pending or unpublished records. Payment confirmation is server-side through the sandbox adapter; frontend callbacks are not payment truth.
