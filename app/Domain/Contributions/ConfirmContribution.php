<?php

namespace App\Domain\Contributions;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Ledger\PilotAccounts;
use App\Domain\Ledger\PostLedgerTransaction;
use App\Domain\Notifications\EssentialNotices;
use App\Models\Contribution;
use App\Models\PaymentIntent;

final class ConfirmContribution
{
    public function __construct(private readonly PostLedgerTransaction $ledger, private readonly AuditRecorder $audit) {}

    /** Invoke only after gateway verification and while the payment row is locked by the caller. */
    public function apply(PaymentIntent $payment): void
    {
        if ($payment->status === 'confirmed') {
            return;
        }
        abort_unless($payment->status === 'pending' && $payment->contribution_id && ! $payment->order_id, 409);
        $contribution = Contribution::query()->where('organization_id', $payment->organization_id)
            ->whereKey($payment->contribution_id)->lockForUpdate()->firstOrFail();
        abort_unless($contribution->status === 'pending' && $contribution->currency === $payment->currency
            && $contribution->amount_minor === ($payment->metadata['checkout_quote']['principal_minor'] ?? $payment->net_minor)
            && $payment->amount_minor === $payment->net_minor + $payment->fee_minor, 409);
        $accounts = app(PilotAccounts::class)->forOrganization($payment->organization_id, $payment->currency);
        if ($payment->net_minor > 0) {
            $this->ledger->execute($payment->organization_id, 'Contribution '.$contribution->public_id, $accounts['CASH_CLEARING'], $accounts['ORGANIZER_FUNDS'], $payment->net_minor, $payment->currency);
        }
        if ($payment->fee_minor > 0) {
            $this->ledger->execute($payment->organization_id, 'Contribution fee '.$contribution->public_id, $accounts['CASH_CLEARING'], $accounts['PLATFORM_REVENUE'], $payment->fee_minor, $payment->currency);
        }
        $payment->update(['status' => 'confirmed', 'confirmed_at' => now()]);
        $contribution->update(['status' => 'confirmed']);
        app(EssentialNotices::class)->receipt($contribution->user_id, (int) $contribution->organization_id, 'contribution',
            $contribution->public_id, $payment->amount_minor, $payment->currency);
        $this->audit->record('contribution.confirmed', Contribution::class, $contribution->id, ['status' => 'pending'], ['status' => 'confirmed'], (int) $payment->organization_id);
    }
}
