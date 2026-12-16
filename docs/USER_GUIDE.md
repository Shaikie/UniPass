# Sandbox pilot walkthrough

1. Start on **Explore events**, sign in, and buy a demo ticket. You can hold general-admission tickets for ten minutes and finish the purchase from **Ticket wallet**.
2. For assigned seating, refresh the seat list and book one seat at a time. The selected seat is held during sandbox checkout and appears on the issued ticket.
3. From **Ticket wallet**, show the QR or full admission code. Use the separate scanner account under **My workspaces → CoICT** to check in the ticket. A second check-in must not admit the attendee.
4. On an unused paid order, a full sandbox refund cancels the order's tickets and releases the inventory. Partial real-money refunds are not supported.
5. Sign in as the organizer to create an event draft, add ticket categories or seats, publish it, and create, submit or close contribution campaigns. A different verified administrator approves publication or returns a campaign with feedback. Ordinary members do not have these controls.
6. A new account can submit its institution and registration number. An authorized institution reviewer approves or rejects the request. Approval creates a membership if one does not already exist. It does not reactivate a suspended membership.
7. The finance clerk submits expenses; two distinct finance reviewers must approve each new expense. Either reviewer may reject. Requests submitted before the two-stage migration retain their original single-review policy. The ledger shows sandbox transactions. Leadership handover records and acknowledgment do not transfer roles automatically.
8. Account recovery and email verification work with the local log mailer. No inbox, payment provider, or student registry is contacted by the demo.

From an authorized server console, `php artisan unipass:enroll coict user@example.org --role=scanner` grants that role to an existing user. Available roles: `organizer`, `scanner`, `finance`, `finance-approver`, `student-reviewer`. University operators should establish a grant/revocation procedure before launch.

### Staff access

The organization administrator opens **Workspaces → Manage staff access and leadership terms**. Create a term, then select a staff role and enter another active member’s verified email. Scheduled grants activate at the term start and expire at its end. **Remove access** revokes an assignment immediately, without deleting the user’s membership or audit history.

For a non-demo installation, an authorized deployment operator creates the first administrator for an active organization after the recipient verifies their email: `php artisan unipass:enroll ORGANIZATION_SLUG VERIFIED_EMAIL --role=organization-admin`. The web UI cannot grant or revoke this bootstrap administrator role.

### Reports

Organizers can view aggregate ticket issuance and valid attendance by event and date range, without attendee data. Staff with finance access can also view sandbox ticket payments, contributions, refunds, and approved expenses. The date filter follows Dar es Salaam time and CSV exports use the same access rules. Refunds are counted on the refund date. For expenses, reports count the amount once on the final approval date in Dar es Salaam time. Approval is not disbursement.

### Sandbox refunds

Open **Ticket wallet → Sandbox payments and refunds** to request a full refund. You will see it marked as requested while the ticket remains valid. A different finance approver reviews it under **Workspaces → Finance → Refund decisions**. Approval cancels unused tickets and posts accounting reversals exactly once. Already scanned tickets cannot be refunded. No real money moves in the sandbox.

### Attendance certificates

After the scheduled end, an organizer can complete the event and enable certificates. Only a participant with a recorded valid check-in can open their certificate from the wallet. Use the browser’s Print command to save it as a PDF. The public code verifies issuance and revocation without exposing the participant’s name; a non-public event’s title is also withheld. Organizers can revoke a certificate by code from the completed event.

### Campus marketplace

An organization with the Campus or Institution plan can accept vendor applications from verified active members. A separate moderator approves each vendor and listing. An approved listing may be tied to an eligible event. Members reserve stock for pickup, see the quoted price and can cancel from the marketplace. Reservations expire after at most 24 hours. Approved vendors record pickup by matching the code with the buyer. No online payment, settlement or platform commission is collected in this workflow.

### Secure staff access

Verify your email, then open **Account security**. Use your current password to start setup, add UniPass to your authenticator app, and enter its current code. Keep the one-use recovery codes in a safe place. Once set up, use a code each time you sign in. Two-step verification is mandatory for staff actions in production; isolated demo accounts do not need to enroll unless the operator explicitly enables the sandbox requirement.

### Sandbox checkout fees

Checkout shows the total and identifies a service fee paid by the buyer or covered by the organizer. The server recalculates the quote before posting a payment. If the displayed total no longer applies, refresh and review it again. Free tickets have no fee. Contribution progress is measured using the amount contributed before fees.

Deployment operators can record a tenant rule with **php artisan unipass:fee-set ORGANIZATION_SLUG ticket 500 --payer=buyer** (use **contribution** for contribution rules and optional **--minimum=AMOUNT_TZS**). This does not activate live billing. Rules apply to future checkouts; historical payments retain their amount, net and fee.

For newly numbered assigned-seating events, organizers can set seats per row.
Members can request a group in the waitlist. A claim holds the whole adjacent
block in one row for ten minutes, then one checkout issues separate ticket
codes. A layout without explicit row and position data can still sell single
seats; it cannot promise adjacency. Group entries do not queue-jump; an
eligible earlier request can hold priority until its full block becomes
available or the queue entry expires.
