# Marketplace sandbox checkout

Enable `UNIPASS_MARKET_SANDBOX_CHECKOUT=true` only in local/testing with
`UNIPASS_PAYMENT_MODE=sandbox`. Then new holds for paid, approved goods
and event add-ons require the buyer to confirm the quoted total in the
workspace before pickup. Free goods and existing reservation-only holds
keep their previous workflow. Turning off the option does not let a vendor
fulfill a sandbox payment-required hold without a confirmed checkout.

The checkout verifies a server-generated sandbox provider reference,
accounts for the exact confirmed amount in clearing and the owning
vendor's separate liability account, and stores an idempotent receipt.
A failed confirmation leaves the hold unchanged and uncharged. An expired
unpaid hold releases availability. A paid hold keeps its stock after the
original hold deadline, to avoid selling something already allocated.
Only the approved vendor can mark it picked up; buyers cannot cancel a
paid hold using the reservation cancellation endpoint.

This is synchronous simulation, not a live store. It neither pays vendors
nor collects money. A real provider, late callbacks, per-vendor settlement,
and market-specific commission remain separate work; do not enable money movement on this sandbox contract.

## Uncollected paid pickups

Buyers can request a full sandbox refund for paid, uncollected items. A request
blocks pickup until a tenant finance approver decides it. Neither the buyer
nor the vendor may approve. Approving verifies the original sandbox charge and
its exact ledger allocation, records one opposite posting, then returns the
stock. Rejecting keeps the reservation paid and available for pickup. Fulfilled
items and partial refunds are not supported. A failed gateway verification
leaves the review open. This process does not move real money.
