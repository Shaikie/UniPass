# Security

Implemented controls include request-scoped tenant context, active-membership checks, integer-only money fields, transactional inventory locks, unique idempotency keys, server-side sandbox payment confirmation, anti-replay ticket state transitions, and append-only audit table protection.

Before production deployment, configure TLS, secure cookies, CSP and security headers, rate limits, MFA for privileged roles, Google OAuth credentials, encrypted sensitive fields, malware scanning for uploads, Sentry-compatible error reporting, encrypted backups, restore drills, retention/deletion workflows, and provider-specific signed webhook verification. Never use the sandbox gateway for live funds.
