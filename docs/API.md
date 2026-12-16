# API surface

The application currently exposes the following HTTP endpoints through Laravel web routes:

- `GET /api/events` — public paginated published event discovery.
- `GET /api/campaigns` — public paginated published campaign discovery.
- `POST /api/ticket-categories/{category}/purchase` — authenticated sandbox purchase; requires `quantity` and an `Idempotency-Key` header.
- `POST /api/ticket-categories/{category}/reserve` — authenticated, Redis-locked ten-minute inventory hold; requires `quantity`.
- `POST /api/campaigns/{campaign}/contribute` — authenticated sandbox contribution; requires `amount_minor` and an `Idempotency-Key` header.
- `POST /api/events/{event}/scan` — authenticated scanner operation; requires `public_id` and the signed ticket `token`; `gate` is optional.
- `POST /api/payments/{payment}/refund` — authenticated owner refund request; accepts `amount_minor` or eligible `ticket_codes`. The separate authorized approval, not the request, posts eligible reversals.
- `POST /api/expenses` — authenticated expense request; requires `organization_id`, `description`, and `amount_minor`.
- `POST /api/expenses/{expense}/decision` — authenticated approval or rejection; the creator cannot decide. New requests require two different eligible reviewers and only final approval is reportable.
- `POST /api/handovers` — authenticated leadership handover creation for an active successor.
- `POST /api/handovers/{handover}/accept` — only the designated successor can accept.
- `GET /api/notifications` — authenticated paginated in-app notifications for the current user with localized system templates and a private no-store response.
- `POST /api/notifications/{notification}/read` — marks only the current user’s notification as read.
- `PUT /api/notification-preferences` — updates one of the `in_app`, `email`, `sms`, or `push` channel preferences.
- `POST /api/events/{event}/seat-holds` — authenticated Redis-locked ten-minute hold for an available event seat; requires `seat_id`.
- `POST /api/events` and `PATCH /api/events/{event}` — organization-member event management with lifecycle validation.
- `POST /api/events/{event}/publish` — publishes a valid draft event.
- `POST /api/campaigns` — authorized organizer campaign creation.
- `PATCH /api/campaigns/{campaign}` — audited draft edit by a tenant campaign manager. Published terms cannot be changed here. A deadline is an exclusive cutoff; offsets are honored and an unzoned date/time is interpreted in East Africa Time.
- `POST /api/campaigns/{campaign}/publish` submits a draft and returns `pending_approval`, not a public listing.
- `POST /api/campaigns/{campaign}/review` lets a verified tenant administrator who neither edited nor submitted the campaign approve and publish, or reject with a reason and return the campaign to draft. Existing published campaigns retain their status.
- `POST /api/campaigns/{campaign}/close` closes a published campaign.

All amounts are integer minor units. Public discovery hides pending or unpublished records. Payment confirmation is server-side through the sandbox adapter; frontend callbacks are not payment truth.
### Student verification

- `GET /api/student-verifications` returns the authenticated user's verification submissions.
- `POST /api/student-verifications` accepts `organization_id` and `student_number` and creates a `pending` submission. The number is encrypted in storage.
- `POST /api/student-verifications/{verification}/review` accepts `status=approved|rejected` and an optional `review_note`; it requires a different user with active `students.review` permission in the same organization.

This workflow records a reviewable institutional claim but does not assert that the identifier exists at an institution. An institutional registry or approved provider remains an external requirement.

### Partner catalog (v1)

See **docs/OPENAPI-PARTNERS.yaml**. An authorized deployment operator issues a narrow read-only token using **php artisan unipass:partner-key-issue ORGANIZATION LABEL --days=90**. Treat the output as a secret. The recipient sends it as an HTTP Bearer token over TLS; do not place it in a URL. A token grants only the named organization’s published public events, never parent/child organizations, payment or personal data. Revoke using **php artisan unipass:partner-key-revoke ORGANIZATION PUBLIC_ID**. The public ID is the part after the up1_ prefix and before the dot. Do not expose the secret in logs or support tickets. No outbound partner notifications are sent.

### Signed sandbox contribution events

The default sandbox confirms contributions synchronously. For local/testing only, set `UNIPASS_SANDBOX_ASYNC_CONTRIBUTIONS=true` and a random `UNIPASS_SANDBOX_WEBHOOK_SECRET` with at least 32 characters to exercise a delayed contributor payment. The fixture endpoint is `POST /api/sandbox/webhooks/contributions`. Sign the timestamp, a literal period and the unmodified JSON body with HMAC-SHA256. Send the lower-case hex signature as `X-UniPass-Signature` and Unix seconds as `X-UniPass-Timestamp`. The body holds the simulator’s ID, reference, `type` (`payment.confirmed` or `payment.failed`), integer `amount_minor`, and `currency`. Obtain fixture references from the disposable test database rather than exposing them publicly.

A verified match posts a contribution once. Expired or previously failed payments that receive late success go to operator review, without issuing credit. The endpoint returns 404 in production. This is a test contract, not a third-party provider API.

Fixed campaigns: signed-in users can read their own progress at
`GET /campaigns/{campaign}/participation`. A verified active tenant member may
opt in with `POST` and `consent: true`, or stop sharing with `DELETE`.
`GET /workspaces/{organization}/campaigns/{campaign}/participants` is a
no-store staff roster with `payment=all|paid|partial|outstanding`, returning
only pseudonymous opt-in records. Anonymous contributions never count here.
