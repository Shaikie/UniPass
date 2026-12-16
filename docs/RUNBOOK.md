# UniPass local runbook

## Already have a checkout?

Back up local settings and inspect `git status --short` before changing branches. Fetch and switch to the handoff branch; do not clone inside the existing checkout. Preserve local work, `.env`, the existing `APP_KEY`, and the MySQL volume. Never use `docker compose down -v` or `migrate:fresh` on a database you want to keep.

Then follow the [README](../README.md) commands, skipping `key:generate` if you already have an application key. Consult `.env.example` to add new development settings manually rather than overwriting your `.env`.

### Docker and Fedora

- Export `LOCAL_UID="$(id -u)" LOCAL_GID="$(id -g)"` before using Compose. The app entrypoint checks write access to Laravel's cache, Blade views, sessions and logs and gives an actionable error.
- The source bind mounts use a shared SELinux label. Do not disable SELinux or make the tree world-writable. If an old root-run container left files the user does not own, inspect ownership under the checkout's `storage` and `bootstrap/cache` before repairing those specific paths.
- Rebuild with `docker compose build app` when the base image or entrypoint changes.
- Run `docker compose logs app nginx mysql` to diagnose a startup failure. The frontend needs a successful build before non-Inertia visits render.
- Optionally start scheduled jobs with `docker compose --profile background up -d worker scheduler`. A checkout checks expiry at request time even without the scheduler.

### Local and CI validation

```sh
docker compose run --rm app vendor/bin/phpstan analyse app --no-progress
docker compose run --rm app vendor/bin/pint --test
docker compose run --rm frontend npm run typecheck
docker compose run --rm frontend npm run build
```

Run the Pest suite only against a **disposable** test database. Feature tests use Laravel's database-reset tools. GitHub CI uses a dedicated fresh MySQL 8 service; SQLite is available for fast local behavior tests, not for validating MySQL locking or deployment.

Email verification and reset links use `MAIL_MAILER=log` in the local pilot. These links are secrets until used or expired. Do not share development email logs.

### Provision a new institution

A deployment operator can add institutions without granting access to their records:

```sh
php artisan unipass:organization-create university-example "Example University" university
php artisan unipass:organization-create campus-example "Example Campus" campus --parent=university-example
php artisan unipass:enroll campus-example VERIFIED_EMAIL --role=organization-admin
php artisan unipass:plan-set campus-example campus
```

Select `core`, `campus`, or `institution` only after the institution’s approval. These commands apply manual entitlements and do not start billing. An optional `--expires=YYYY-MM-DD` ends the plan at the beginning of that date in Dar es Salaam. Existing appointments are not silently revoked on a downgrade; new assignments cannot create time slots that exceed the current plan’s staff seat limit. Parents and children have separate permissions.

### Ledger integrity

Run **php artisan unipass:ledger-verify** before accepting a sandbox finance build. The scheduled command runs nightly at 01:00 EAT, flags unbalanced and cross-organization entries in logs, and returns a nonzero exit code if anything is wrong. It never changes ledger records. Configure production alert delivery before going live.


### Internal payment consistency checks

Run `php artisan unipass:payments-verify <organization-slug>` against a quiet
staging copy or during a maintenance window. It checks closed checkout records
and matching payment and refund records within one organization. Exit 0 means
none of the implemented checks found a discrepancy; exit 1 reports up to 100
issues; exit 2 means the organization was not found. The command does not
change records, query a provider, or attest to bank settlement. Also run
`php artisan unipass:ledger-verify --organization=<organization-slug>` for
ledger balance. Investigate any discrepancy before accepting a settlement;
never edit the ledger to make a report pass.


### Sandbox payments confirmed after expiry

The tenant workspace Finance section lists late sandbox payments. An operator
can request full compensation with a reason. A separate finance approver
approves or rejects it under Refund decisions. Only a recorded, verified
successful callback qualifies. Approval uses the sandbox gateway and never
restores expired inventory, fulfills the old order, or posts an organizer
ledger reversal (no original proceeds were posted). The decision and its
reason are kept in the audit trail. This procedure cannot refund real funds.

### Compare a provider statement without live keys

Normalize a provider-owned settlement extract to the CSV header
`kind,reference,amount_minor,currency,provider_fee_minor`. Use positive charge
or refund amounts in whole minor units, with a charge or refund reference from
the provider and zero refund fee until separate refund costs are supported.
Include entries from the named provider for a single tenant and inclusive EAT
date range. It covers ticket and contribution charges, refunds, sandbox marketplace charges and refunds, and settled sandbox plan invoices. Run:

```sh
php artisan unipass:reconcile-statement coict sandbox 2026-12-15 2026-12-15 /restricted/statement.csv
```

Use a protected local file rather than attaching real records to an issue.
Exit 0 means the supplied records match, 1 means differences need review, and 2
means the input is invalid or late payment review is still open. No transfer,
provider API call, settlement mark, or ledger posting occurs. Run the separate
ledger integrity check, review exceptions, and verify bank settlement with the
approved provider before marking anything paid out.


### General-admission ticket waitlist

Members can queue for a single ticket or a group up to the category's per-order
limit. The waitlist serves entries in join order; a group only claims when all
its tickets are available. Existing holds remain valid, but new direct holds
and purchases cannot bypass active entries. A successful claim makes one
reservation for the whole group, visible in the member's wallet. Checkout
uses normal sandbox payment and issues one QR per person under the purchaser's
account. There is no assigned-seat waitlist or shared group QR in this flow.
Members check their position and claim manually; there is no outbound alert.
Queue membership expires within 24 hours and inactive members are skipped.

### Event moderation and member announcements

Production requires an independent tenant administrator to approve a draft
before it is listed. Local/testing tenants retain legacy direct publication
unless their tenant feature flags explicitly contain the boolean
`event_moderation_required: true`. The organizer submits via the workspace;
another authorized administrator approves or returns the event to draft with
a reason. Reviewed event details cannot be edited after approval; organizers
can post follow-up announcements. Announcements are plain text and only
active members of that event's organization can read them. No messages are
sent outside the platform.


### Download workspace reports and sandbox receipts

Finance and event staff can export the same inclusive EAT date range as CSV,
PDF or XLSX from Workspace → Reports. Finance figures are only present for
actors with finance permission. Very large exports should use CSV, which
streams instead of buffering the report (PDF limit: 1,000 rows; XLSX: 5,000
rows, including headers). Late sandbox compensation is shown separately
from refunds of booked proceeds. The buyer's wallet offers PDF sandbox
receipts for confirmed or refunded payments; these never represent real money.


### Ticket promotions

Organizers can create and disable an event-specific promotion under Event
Management. Use basis points (2,500 means 25%), a start and expiration time
in EAT, and an order quota. Members preview the discount and final sandbox
total before paying. Fees apply to the discounted subtotal. The server
rechecks eligibility, quota and the expected amount inside checkout. Pending
checkouts reserve quota only until their deadline; confirmed and subsequently
refunded orders count toward the quota. Existing started checkouts retain their
verified price when the promotion is disabled. Promotions are sandbox ticket
discounts only and do not affect campaign contributions.


Close ticket sales without closing online admission. New sales and reservations
stop; valid admission codes and in-flight authorized payments are still
honored. Cancel or postpone before the start only after open/paid orders have
been resolved. Rescheduling returns the event to draft for the normal review
and publishing workflow.

Organizers may replace a draft cover with JPEG, PNG or WebP up to 2 MB and 4096
pixels on either side. Uploads are kept on the private local disk and served
only through the authorized image endpoint. Provision a persistent shared
private disk for horizontally scaled workers. Do not place the cover directory
in the public web root; use only approved display images without sensitive
embedded metadata.
### Outbound partner event webhooks (off by default)

Operations maintains `UNIPASS_PARTNER_WEBHOOK_DESTINATIONS` as a JSON object
of approved aliases. Each value contains the exact organization slug
(`organization`), an approved public HTTPS URL (`url`), and a random
32-byte-or-longer signing secret (`secret`). Keep this JSON in deployment
secrets, never in Git or workstation shell history. Tenants cannot submit URLs.
Platform operators opt in an approved alias per tenant with
`php artisan unipass:partner-webhook <organization> <alias> enable`.
Use `disable` to cancel queued deliveries. A network request already in flight
cannot be recalled. Global delivery requires the explicit
`UNIPASS_PARTNER_WEBHOOKS_ENABLED=true` flag and an available PHP cURL handler;
use production egress restrictions in addition to the pinned, globally routable
IPv4 check. No query strings, redirects, user credentials in URLs or proxies
are supported. IPv6-only destinations are not supported.

The outbox records one `event.published` message per subscription/event and
sends only public event catalogue fields; current visibility and tenant state
are checked before sending. Receivers verify
`X-UniPass-Signature` as the lowercase hex HMAC-SHA256 of
`X-UniPass-Timestamp + "." + exact request body`, enforce replay tolerance,
and deduplicate on the stable `X-UniPass-Event-Id`. A 2xx status acknowledges
delivery. Due work is retried up to five times with backoff; terminal status and
the last HTTP status are stored without response bodies or secrets. With
delivery disabled, outbox entries may queue but no traffic is sent.
### Formal leadership handover

In the organization workspace select **Formal leadership handovers**. An
administrator records the position, verified holder, and current leadership
term. The holder records unfinished work and confirms the checklist before
sending the record to another active, verified member. The recipient may
accept after acknowledging the briefing, or decline. A different organization
administrator approves or rejects the accepted request. After approval, only
the recorded position holder changes; role assignments and system access do
not transfer. Grant or revoke those separately under the existing term-bound
staff workflow. Do not include passwords, personal details, or payment
credentials in the transition summary.

### MySQL error 1419 during sandbox migrations

The bundled Compose MySQL is for local testing with synthetic data. MySQL 8 enables binary logging by default, which can block the local app account from creating immutable audit and ledger triggers. This checkout sets `--skip-log-bin` only on the bundled sandbox service, not on production MySQL. If your existing **local sandbox** already started before that change, run `docker compose up -d --wait mysql redis`, then rerun `docker compose run --rm app php artisan migrate`. Compose reuses the named database volume. Keep your existing `.env` and application key; do not grant the app root privileges or delete the volume.
