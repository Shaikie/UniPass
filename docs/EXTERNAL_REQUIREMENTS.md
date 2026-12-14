# Integration and go-live requirements

Do not put keys, passwords, real student details or payment data in commits or issue comments. Store credentials in the deployment's secret manager.

| Integration | Local behavior | Before launch |
| --- | --- | --- |
| Application & infrastructure | Loopback Compose, demo data | Set `APP_ENV=production`, `APP_DEBUG=false`, a stable generated `APP_KEY`, HTTPS origin, secure cookies, MySQL and Redis credentials, backups and monitoring. Keep `UNIPASS_DEMO_SEED=false`. |
| Email | Laravel signed verification and reset links, logged locally | Set `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, the provider's TLS settings and a verified sender. Test delivery and link host. Protect mail logs. |
| Payment | Deterministic fake confirmations; disabled outside local/test | Select the contracted provider. Implement its authenticated payment and signed-webhook contract, settlement/reconciliation, and refund behavior, then use test credentials and obtain sign-off. **Keys alone do not enable live payments.** Keep real checkout disabled until then. |
| Identity & membership | Local account / institutional staff review | Confirm campus approval, first administrator provisioning, document retention and legal notices. Google OAuth and registry matching are not wired. Production staff permissions require an authenticator and the holder’s verified email. |
| Notifications | In-app activity; local email for account actions | Production SMS, push, receipts and bulk notification delivery require separate adapters and credentials. |
| Operations | Finance records and sandbox ledger | Settle through an approved account after reconciliation, document an incident/backup recovery process, run a MySQL concurrency test and obtain pilot approval. |

No external service is required to run the sandbox. Use institutional authorization and test data for validation.

The `PaymentGateway` contract separates provider initiation, confirmation, refund and signature verification. Only the sandbox adapter is bound today. The optional `UNIPASS_SANDBOX_WEBHOOK_SECRET` configures synthetic signature tests; it is not a live provider key or a public webhook route. Provider-specific settlement, delayed delivery and webhook accounting require integration and contract tests before real money can move.
