# Essential notices

Confirmed sandbox ticket payments and contributions create private in-app
receipts. Password reset and MFA enrollment create private security alerts.
These notices ignore opt-out preferences; optional channel preferences remain
visible and configurable from the portal. A receipt never includes an
admission token, secret, or checkout credential.

For synthetic local/test data, set `UNIPASS_SANDBOX_NOTICE_EMAIL=true` and
retain Laravel's `log` transport under the log mailer. This adds one durable
email outbox record per essential notice. The scheduler or
`php artisan unipass:notices-drain` processes it via the explicit log mailer,
not the configured default. No network email is sent. Delivery records and the
`X-UniPass-Notice` header permit identifying repeat log entries after a
worker crash. Use synthetic accounts only; log messages contain destination
addresses and should not be shared externally.

External SMS and push ports resolve to disabled adapters with no credentials
and cannot send. Their portal preferences do not activate delivery. Live
receipt and security email routing and consented verified devices/numbers
remain separate integration work.

The in-app inbox localizes known receipt and security templates to the selected
English or Kiswahili display language. It never translates user-entered content
or replaces the original persisted notification. Local logged mail includes
both versions for these known templates. The log-only delivery boundary and
idempotency behavior do not change.
