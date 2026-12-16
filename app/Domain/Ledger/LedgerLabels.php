<?php

namespace App\Domain\Ledger;

final class LedgerLabels
{
    public static function account(string $name): string
    {
        return match ($name) {
            'Provider clearing', 'Organizer funds', 'Platform commission revenue',
            'Sandbox settled cash', 'Sandbox invoice settled cash', 'Sandbox provider fee expense',
            'Sandbox plan invoice clearing', 'Sandbox plan invoice revenue' => __($name),
            default => preg_match('/\AMarketplace vendor #([0-9]+) funds\z/', $name, $match) === 1
                ? __('Marketplace vendor #:reference funds', ['reference' => $match[1]]) : $name,
        };
    }

    public static function description(string $description): string
    {
        // Translate only canonical postings with the expected identifier shape.
        // The stored description remains stable for reconciliation.
        $patterns = [
            '([0-9A-HJKMNP-TV-Z]{26})' => ['Ticket payment', 'Platform fee', 'Contribution', 'Contribution fee', 'Marketplace payment', 'Marketplace refund'],
            '([0-9]+)' => ['Refund', 'Refund fee', 'Sandbox checkout settlement', 'Sandbox marketplace settlement',
                'Sandbox institution settlement', 'Sandbox checkout provider fees', 'Sandbox institution invoice'],
        ];
        foreach ($patterns as $reference => $labels) {
            foreach ($labels as $label) {
                if (preg_match('/\A'.preg_quote($label, '/').' '.$reference.'\z/', $description, $match) === 1) {
                    return __($label.' :reference', ['reference' => $match[1]]);
                }
            }
        }

        return $description;
    }
}
