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

The `PaymentGateway` contract separates provider initiation, confirmation, refund and signature verification. Only the sandbox adapter is bound today. The optional `UNIPASS_SANDBOX_WEBHOOK_SECRET` configures signed contribution events in the local/test simulator; it is not a live provider key. Live provider settlement and webhook contracts are not wired.

### Optional Google sign-in

Configure **GOOGLE_OAUTH_CLIENT_ID**, **GOOGLE_OAUTH_CLIENT_SECRET**, and **GOOGLE_OAUTH_REDIRECT_URI** only if the institution approves Google sign-in. Register the exact HTTPS callback ending in **/oauth/google/callback** in the Google project. Leave all three empty to disable the sign-in option. Existing users must explicitly link the Google identity matching their verified UniPass email using their current UniPass password. The app never auto-links by email and still requires a second factor for users who enrolled it. Sandbox tests mock Google; credentials and a live provider test are required before declaring this integration verified.
