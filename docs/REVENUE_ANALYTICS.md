# Revenue and tenant analytics

Platform commission is read-only at `/platform/revenue`. No seed user gets the
cross-tenant grant. Tenant roles do not confer platform access. A trusted shell
administrator can grant or revoke the distinct platform-finance role:

```sh
php artisan unipass:platform-finance <user-id> grant
php artisan unipass:platform-finance <user-id> revoke
```

Grant and access both require verified email and enrolled MFA. The request also
requires an MFA-authenticated session. Changes are recorded in the audit log.

The dashboard groups by currency and reports gross commission booked to the
immutable ledger, fee reversals, net booked, and unexpired pending quotes.
Pending quotes are not revenue. Sandbox postings are not real cash. Settled
platform commission is explicitly unverified until a provider's statement and
platform commission attribution are available. Organizer payout records must
not be treated as platform commission settlement.

Tenant Event Analytics is linked from each authorized staff workspace. It lists
lifetime issued, cancelled and distinct admitted counts and event capacity for
up to 50 recent events, without attendee details or organization revenue. Use
the existing reports page for date-filtered data and downloads.
