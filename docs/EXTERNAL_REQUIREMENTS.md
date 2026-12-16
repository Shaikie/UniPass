# Integration and go-live requirements

Do not put keys, passwords, real student details or payment data in commits or issue comments. Store credentials in the deployment's secret manager.

| Integration | Local behavior | Before launch |
| --- | --- | --- |
| Application & infrastructure | Loopback Compose, demo data | Set `APP_ENV=production`, `APP_DEBUG=false`, a stable generated `APP_KEY`, HTTPS origin, secure cookies, MySQL and Redis credentials, backups and monitoring. Keep `UNIPASS_DEMO_SEED=false`. |
| Email | Laravel signed verification and reset links, logged locally | Set `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, the provider's TLS settings and a verified sender. Test delivery and link host. Protect mail logs. |
| Payment | Deterministic fake confirmations; disabled outside local/test | Select the contracted provider. Implement its authenticated payment and signed-webhook contract, settlement/reconciliation, and refund behavior, then use test credentials and obtain sign-off. **Keys alone do not enable live payments.** Keep real checkout disabled until then. |
| Identity & membership | Local account / institutional staff review | Confirm campus approval, first administrator provisioning, document retention and legal notices. Google OAuth is implemented but requires approved credentials and a live provider test. Registry matching is not wired. Production staff permissions require an authenticator and the holder’s verified email. |
| Notifications | In-app activity; local email for account actions | Production SMS, push, receipts and bulk notification delivery require separate adapters and credentials. |
| Operations | Finance records and sandbox ledger | Settle through an approved account after reconciliation, document an incident/backup recovery process, run a MySQL concurrency test and obtain pilot approval. |

No external service is required to run the sandbox. Use institutional authorization and test data for validation.

The `PaymentGateway` contract separates provider initiation, confirmation, refund and signature verification. Only the sandbox adapter is bound today. The optional `UNIPASS_SANDBOX_WEBHOOK_SECRET` configures signed contribution and ticket events in the local/test simulator; it is not a live provider key. Live provider settlement and webhook contracts are not wired.

### Optional Google sign-in

Configure **GOOGLE_OAUTH_CLIENT_ID**, **GOOGLE_OAUTH_CLIENT_SECRET**, and **GOOGLE_OAUTH_REDIRECT_URI** only if the institution approves Google sign-in. Register the exact HTTPS callback ending in **/oauth/google/callback** in the Google project. Leave all three empty to disable the sign-in option. Existing users must explicitly link the Google identity matching their verified UniPass email using their current UniPass password. The app never auto-links by email and still requires a second factor for users who enrolled it. Sandbox tests mock Google; credentials and a live provider test are required before declaring this integration verified.

### Delayed sandbox ticket payments

Set `UNIPASS_SANDBOX_ASYNC_TICKETS=true` and provide a local-only
`UNIPASS_SANDBOX_WEBHOOK_SECRET` in a development or test environment using
`UNIPASS_PAYMENT_MODE=sandbox`. Paid ticket orders start pending. They hold
inventory, and any selected seat, for up to ten minutes. Free orders still
complete immediately. The simulator accepts signed `payment.confirmed` and
`payment.failed` events at `POST /api/sandbox/webhooks/tickets`. As with the
contribution simulator, sign the timestamp, a dot, and the exact request body;
send the hex HMAC-SHA256 in `X-UniPass-Signature` and the Unix seconds in
`X-UniPass-Timestamp`. The signed event contains `id`, `type`, `reference`,
`currency` and integer `amount_minor`. Use a unique event ID per event and the
persisted sandbox reference from the test database. A delayed success after
expiry or failure goes to review and never issues tickets or posts funds.
The expiry command is scheduled each minute and can be run manually with
`php artisan unipass:sandbox-expire-tickets`. The wallet displays pending and
unresolved orders. This simulator does not connect to a live provider.

### Sandbox settlement rehearsal

On the organization reports page in local/testing sandbox mode, finance can
submit a CSV of a closed East Africa Time period (up to 31 days) using
`kind,reference,amount_minor,currency,provider_fee_minor`. Choose ticket and contribution checkout, marketplace, or institution invoices.
Include only confirmed charges and completed refunds from the selected scope.
Exclude late payments that never posted proceeds and historical sandbox
invoices without a linked clearing entry. Newly confirmed sandbox invoices
post to a separate invoice clearing account. Use TZS. A synthetic checkout charge can include a bounded provider fee if the payment has no previously allocated provider cost. Refunds, marketplace and invoices still require zero provider fee. Include
every eligible row for the window. Overlapping active windows in the same scope are rejected. Marketplace
entries must match their exact clearing ledger postings. The vendor payable
is unchanged; this does not pay vendors.

A separate finance approver can reject it or post the verified positive
net. On posting, the application rechecks the snapshot and clearing
balance, then debits the sandbox settled cash asset and credits provider
clearing for the exact net, using invoice-only accounts for invoice batches. A positive checkout provider fee is separately debited to sandbox provider-fee expense and credited to clearing. It does not change the ticket price, organizer payable, platform commission, or refund amount. A repeated approval cannot post twice. The
sandbox asset is a simulated ledger balance only; no money is moved. Live
provider mappings, real fee allocation, negative-net settlement, bank transfers and vendor
payouts are not enabled by this rehearsal.

### Monthly sandbox rehearsal

The automatic monthly contribution option is off by default. To rehearse it
locally, set `UNIPASS_SANDBOX_RECURRING_CONTRIBUTIONS=true` in sandbox mode
and run the scheduler or `php artisan unipass:sandbox-run-monthly-contributions`.
A verified member sets a maximum total per payment, including fees, when
creating a monthly schedule. Processing is limited to the East Africa Time
due date, never charges real money, does not repeat an existing attempt, and
does not run canceled schedules. Missed payments remain manual.
