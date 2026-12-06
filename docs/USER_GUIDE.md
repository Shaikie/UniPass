# Local user guide

The public homepage lists published events and campaigns. Sign in through `/login` with the seeded demo account, then open the student portal at `/dashboard`. Authenticated API clients can purchase sandbox tickets or contribute to a campaign with a unique `Idempotency-Key` header. The sandbox confirms deterministically and stores the result in the payment and ledger tables.

The current build is a development pilot, not a complete production operator console. Organizer, finance, scanner, university administrator, vendor, and platform administrator workflows are tracked in `docs/IMPLEMENTATION_STATUS.md` and are not presented as complete merely because their later-phase tables exist.
