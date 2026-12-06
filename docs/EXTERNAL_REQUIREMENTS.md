# External requirements

The following are intentionally not enabled in the development environment:

- Google OAuth client ID and secret for Socialite login.
- SMTP credentials or a transactional email provider for verification, password reset, receipts, and notifications.
- TOTP/MFA enrollment policy and recovery-code support for privileged users.
- Production payment-provider credentials and signed webhook contracts for M-Pesa, Mixx by Yas, Airtel Money, HaloPesa, cards, or banks.
- SMS and push notification provider credentials.
- Sentry DSN or another approved error-reporting endpoint.
- Production domain, TLS certificates, object storage, backup destination, and deployment credentials.
- Institutional approval for real student verification data, financial settlement accounts, retention periods, and privacy notices.

For each integration, the codebase should use an interface plus a deterministic local adapter. Real-money processing must remain disabled until provider documentation, credentials, legal approval, webhook signing, reconciliation, and operational ownership are verified.
