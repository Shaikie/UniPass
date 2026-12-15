<?php

namespace App\Domain\Payments;

use Illuminate\Support\Facades\DB;

final class VerifyPaymentRecords
{
    /**
     * Compare persisted checkout records; this does not attest to provider settlement.
     *
     * @return list<array{type: string, id: int, issue: string}>
     */
    public function issues(int $organization, int $limit = 100): array
    {
        $settled = ['confirmed', 'refunded', 'compensated'];
        $issues = [];
        foreach (DB::table('payment_intents')->where('organization_id', $organization)->whereIn('status', $settled)->lazyById() as $payment) {
            $issue = null;
            if (($payment->order_id === null) === ($payment->contribution_id === null)) {
                $issue = 'Payment must link to exactly one checkout';
            } elseif (! $payment->provider_reference || (int) $payment->amount_minor !== (int) $payment->net_minor + (int) $payment->fee_minor + (int) $payment->provider_cost_minor) {
                $issue = 'Missing provider reference or unbalanced payment amounts';
            } else {
                $isOrder = $payment->order_id !== null;
                $record = DB::table($isOrder ? 'orders' : 'contributions')->where('organization_id', $organization)
                    ->where('id', $payment->order_id ?? $payment->contribution_id)->first();
                $expectedStatus = $isOrder && $payment->status === 'confirmed' ? 'paid' : $payment->status;
                $quote = json_decode($payment->metadata ?? '{}', true);
                $expectedAmount = $isOrder
                    ? (int) $payment->amount_minor
                    : (int) ($quote['checkout_quote']['principal_minor'] ?? $payment->net_minor);
                if (! $record || $record->status !== $expectedStatus || $record->currency !== $payment->currency
                    || (int) ($isOrder ? $record->total_minor : $record->amount_minor) !== $expectedAmount) {
                    $issue = 'Checkout tenant, status, currency or amount does not match payment';
                }
            }
            if ($issue === null) {
                $sum = 0;
                $allSelected = true;
                $refunds = DB::table('refunds')->where('organization_id', $organization)->where('payment_intent_id', $payment->id)
                    ->where('status', 'completed')->orderBy('id')->cursor();
                foreach ($refunds as $refund) {
                    $sum += (int) $refund->amount_minor;
                    $allSelected = $allSelected && ! empty($refund->ticket_codes);
                    if ((int) $refund->amount_minor < 1 || $refund->currency !== $payment->currency
                        || empty($refund->provider_reference) && ! ((int) $refund->amount_minor === (int) $payment->amount_minor && ! empty($quote['refund_reference']))) {
                        $issue = 'Refund does not have a matching completed record and provider reference';
                        break;
                    }
                }
                $remainingValid = $payment->status === 'confirmed' && ($sum === 0 || ($payment->contribution_id !== null || $allSelected) && $sum < (int) $payment->amount_minor);
                $closedValid = in_array($payment->status, ['refunded', 'compensated'], true) && $sum > 0 && $sum === (int) $payment->amount_minor;
                if (! ($remainingValid || $closedValid)) {
                    $issue = 'Refund does not have a matching completed record and provider reference';
                }
            }
            if ($issue !== null) {
                $issues[] = ['type' => 'payment', 'id' => (int) $payment->id, 'issue' => $issue];
                if (count($issues) >= $limit) {
                    return $issues;
                }
            }
        }

        foreach (['orders' => ['paid', 'order_id'], 'contributions' => ['confirmed', 'contribution_id']] as $table => [$paidStatus, $relation]) {
            $matches = DB::table($table.' as c')->where('c.organization_id', $organization)->whereIn('c.status', [$paidStatus, 'refunded', 'compensated'])
                ->whereRaw("(SELECT COUNT(*) FROM payment_intents p WHERE p.organization_id = c.organization_id AND p.$relation = c.id AND p.status IN (?, ?, ?)) <> 1", $settled)
                ->orderBy('c.id')->limit($limit - count($issues))->pluck('c.id');
            foreach ($matches as $id) {
                $issues[] = ['type' => $table, 'id' => (int) $id, 'issue' => 'Checkout does not have exactly one settled payment'];
            }
            if (count($issues) >= $limit) {
                break;
            }
        }

        return $issues;
    }
}
