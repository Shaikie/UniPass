<?php

namespace App\Domain\Ledger;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class PilotAccounts
{
    /** @return Collection<string, int> */
    public function forOrganization(int $organizationId, string $currency): Collection
    {
        $names = [
            'CASH_CLEARING' => ['Provider clearing', 'asset'],
            'ORGANIZER_FUNDS' => ['Organizer funds', 'liability'],
            'PLATFORM_REVENUE' => ['Platform commission revenue', 'revenue'],
        ];
        foreach ($names as $code => [$name, $type]) {
            DB::table('ledger_accounts')->insertOrIgnore([
                'organization_id' => $organizationId, 'code' => $code, 'name' => $name,
                'type' => $type, 'currency' => $currency, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $accounts = DB::table('ledger_accounts')->where('organization_id', $organizationId)
            ->where('currency', $currency)->whereIn('code', array_keys($names))->pluck('id', 'code')->map(fn ($id): int => (int) $id);
        abort_unless($accounts->count() === count($names), 409, __('This organization has not configured its currency ledger.'));

        return $accounts;
    }
}
