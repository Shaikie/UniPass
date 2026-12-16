# Checkout fee rules

Fee rules affect new checkouts only. Existing payment amounts and ledger lines do
not change. Public checkout and the wallet use the same calculation as purchase;
a stale expected total is rejected by the server.

The priority is: tenant event type (tickets only), tenant override for the active
plan (payg when no active subscription exists), tenant default, platform default.
A free ticket or a campaign classified as welfare, medical, or funeral always pays
zero platform fee, including minimums. Classify the campaign in the organizer form
before publishing. Existing campaigns default to general and may need classification
review when upgrading real data. No information about beneficiaries is collected.

An authorized console operator can use:

```sh
php artisan unipass:fee-set coict ticket 400
php artisan unipass:fee-set coict ticket 250 --plan=payg
php artisan unipass:fee-set coict ticket 150 --event-type=academic
php artisan unipass:fee-set coict contribution 0 --minimum=0
```

Plan overrides are per tenant. Use only one override selector per command.
Event types are general, academic, social, sport, and fundraising.
The payer can be `buyer` or `organizer`, and `--minimum` uses integer TZS.
