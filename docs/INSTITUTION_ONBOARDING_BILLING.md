# University onboarding and sample billing

Verified users can submit an application from the portal. The request creates
no organization or account privilege. A platform operator with authenticated
shell access lists pending requests using `php artisan unipass:institution-applications`.
Independently verify the applicant’s university authority and the requested
university name and identifier before deciding. Record the authenticated
operator’s identifier in the audit label:

```
php artisan unipass:institution-application-decide 12 approve --operator=operator-id
```

Use `reject` to reject. Approval creates only the requested university and its
first administrator; it does not inherit any other authority. Create campuses,
colleges and other descendants through the documented hierarchy provisioning
commands. No external messages are sent.

University/college administrators may stage a single open sample plan invoice
from their institution billing page when the local/test sandbox is enabled.
Amounts are synthetic and not a pricing commitment. A platform operator settles
or voids it by tenant slug and invoice number:

```
php artisan unipass:institution-invoice-decide example-university 12 settle --operator=operator-id
```

Settlement confirms with the sandbox gateway and enables the sample plan for
one calendar month. The sample invoice and audit are separate from the
organizer ledger. No real collection, auto-renewal, external provider,
bank settlement or production billing is enabled.
