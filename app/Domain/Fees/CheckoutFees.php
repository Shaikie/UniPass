<?php

namespace App\Domain\Fees;

use App\Domain\Audit\AuditRecorder;
use App\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class CheckoutFees
{
    public const OPERATIONS = ['ticket', 'contribution'];

    public function __construct(private readonly FeeEngine $engine, private readonly AuditRecorder $audit) {}

    public function settings(int $org, string $operation): array
    {
        $rule = DB::table('fee_rules')->where('organization_id', $org)->where('operation', $operation)->first();

        return $this->normalize($rule, $operation);
    }

    public function decorate(Collection $records, string $operation): Collection
    {
        $rules = DB::table('fee_rules')->whereIn('organization_id', $records->pluck('organization_id')->unique())
            ->where('operation', $operation)->get()->keyBy('organization_id');
        foreach ($records as $record) {
            $record->checkout_fee = $this->normalize($rules->get($record->organization_id), $operation);
        }

        return $records;
    }

    public function quote(int $principal, array $rule): array
    {
        $fee = $principal === 0 ? 0 : min($principal, $this->engine->commission($principal, $rule['basis_points'], $rule['minimum_minor']));
        $paidByOrganizer = $rule['payer'] === 'organizer';

        return [
            'principal_minor' => $principal,
            'fee_minor' => $fee,
            'total_minor' => $paidByOrganizer ? $principal : $principal + $fee,
            'net_minor' => $paidByOrganizer ? $principal - $fee : $principal,
            'payer' => $rule['payer'],
            'basis_points' => $rule['basis_points'],
            'minimum_minor' => $rule['minimum_minor'],
        ];
    }

    public function set(Organization $organization, array $data): void
    {
        $data = Validator::make($data, [
            'operation' => ['required', Rule::in(self::OPERATIONS)],
            'basis_points' => 'required|integer|min:0|max:2500',
            'minimum_minor' => 'required|integer|min:0|max:100000',
            'payer' => 'required|in:buyer,organizer',
        ])->validate();

        DB::transaction(function () use ($organization, $data) {
            Organization::query()->whereKey($organization->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $keys = ['organization_id' => $organization->id, 'operation' => $data['operation']];
            $before = $this->settings((int) $organization->id, $data['operation']);
            DB::table('fee_rules')->upsert([
                [...$keys, 'basis_points' => (int) $data['basis_points'], 'minimum_minor' => (int) $data['minimum_minor'],
                    'payer' => $data['payer'], 'created_at' => now(), 'updated_at' => now()],
            ], ['organization_id', 'operation'], ['basis_points', 'minimum_minor', 'payer', 'updated_at']);
            $id = DB::table('fee_rules')->where($keys)->value('id');
            $this->audit->record('checkout.fee_rule.changed', 'fee_rule', $id, $before,
                $this->settings((int) $organization->id, $data['operation']), (int) $organization->id);
        }, 3);
    }

    private function normalize(?object $rule, string $operation): array
    {
        return [
            'basis_points' => (int) ($rule->basis_points ?? ($operation === 'ticket' ? 500 : 0)),
            'minimum_minor' => (int) ($rule->minimum_minor ?? 0),
            'payer' => $rule->payer ?? 'buyer',
        ];
    }
}
