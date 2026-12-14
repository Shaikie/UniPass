# Sandbox pilot walkthrough

1. Start on **Explore events**, sign in, and buy a demo ticket. You can hold general-admission tickets for ten minutes and finish the purchase from **Ticket wallet**.
2. For assigned seating, refresh the seat list and book one seat at a time. The selected seat is held during sandbox checkout and appears on the issued ticket.
3. From **Ticket wallet**, show the QR or full admission code. Use the separate scanner account under **My workspaces → CoICT** to check in the ticket. A second check-in must not admit the attendee.
4. On an unused paid order, a full sandbox refund cancels the order's tickets and releases the inventory. Partial real-money refunds are not supported.
5. Sign in as the organizer to create an event draft, add ticket categories or seats, publish it, and create or close contribution campaigns. Ordinary members do not have these controls.
6. A new account can submit its institution and registration number. An authorized institution reviewer approves or rejects the request. Approval creates a membership if one does not already exist. It does not reactivate a suspended membership.
7. The finance clerk submits expenses; a separate finance approver decides them. The ledger shows sandbox transactions. Leadership handover records and acknowledgment do not transfer roles automatically.
8. Account recovery and email verification work with the local log mailer. No inbox, payment provider, or student registry is contacted by the demo.

From an authorized server console, `php artisan unipass:enroll coict user@example.org --role=scanner` grants that role to an existing user. Available roles: `organizer`, `scanner`, `finance`, `finance-approver`, `student-reviewer`. University operators should establish a grant/revocation procedure before launch.
