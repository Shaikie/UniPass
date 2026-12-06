# Testing

CI currently runs migrations and seeders, Pest, Larastan, Pint formatting, the Vite production build, and HTTP smoke checks. Unit coverage includes tenant context and fee rounding.

The next required test layers are tenant-boundary authorization, payment lifecycle and duplicate webhook cases, ledger balance/reversal, concurrent inventory, check-in replay, contribution approval, expense separation of duties, leadership expiry, Redis seat holds, and Playwright journeys for register > buy > receive > scan and campaign contribution.

Do not weaken a failing security assertion or replace an unverified provider integration with a real-money call.
