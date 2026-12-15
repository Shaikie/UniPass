# Testing

CI currently runs migrations and seeders, Pest, Larastan, Pint formatting, the Vite production build, and HTTP smoke checks. Unit coverage includes tenant context and fee rounding.

The next required test layers are tenant-boundary authorization, payment lifecycle and duplicate webhook cases, ledger balance/reversal, concurrent inventory, check-in replay, contribution approval, expense separation of duties, leadership expiry, Redis seat holds, and Playwright journeys for register > buy > receive > scan and campaign contribution.

Do not weaken a failing security assertion or replace an unverified provider integration with a real-money call.

Browser CI uses the Chrome binary in GitHub’s [Ubuntu 24.04 runner image](https://github.com/actions/runner-images/blob/main/images/ubuntu/Ubuntu2404-Readme.md), avoiding an extra browser download. For local runs, start the app against a disposable seeded database, set `UNIPASS_E2E_URL` and `PLAYWRIGHT_CHROMIUM_EXECUTABLE`, and run `npm run test:e2e`. The simultaneous checkout/admission check runs only when the test environment uses MySQL.

The MySQL workflow also runs 200 synthetic buyers against 50 tickets via 16 concurrent domain workers. This isolates the transactional checkout path from network and rendering latency. It fails unless exactly 50 purchases and 50 verified sandbox payments produce 50 tickets, and all other buyers receive a sold-out response. The output records observed p95 domain time and total runtime. Run this only against a disposable test database: the synthetic ledger history is append-only.

### Baseline-free financial static analysis

Run `vendor/bin/phpstan analyse -c phpstan-finance.neon --no-progress --memory-limit=512M`
with installed Composer dev dependencies. This CI gate applies real Larastan
level 8 to the fee and ledger modules, without a baseline or ignored errors.
The existing broader static-analysis check stays enabled. For a full level-8
inventory, pass `app` explicitly to override the scoped paths; work through
reported errors before changing the production-readiness gate.
