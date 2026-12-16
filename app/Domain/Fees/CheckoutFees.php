<?php

namespace App\Domain\Fees;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Organizations\Entitlements;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * @phpstan-type FeeRule array{basis_points: int, minimum_minor: int, payer: 'buyer'|'organizer'}
 * @phpstan-type FeeQuote array{principal_minor: int, fee_minor: int, total_minor: int, net_minor: int, payer: 'buyer'|'organizer', basis_points: int, minimum_minor: int}
 */
final class CheckoutFees
{
    public const OPERATIONS = ['ticket', 'contribution'];

    public const EVENT_TYPES = ['general', 'academic', 'social', 'sport', 'fundraising'];

    public const CAMPAIGN_TYPES = ['general', 'welfare', 'medical', 'funeral'];

    public function __construct(private readonly FeeEngine $engine, private readonly AuditRecorder $audit) {}

    /** @return FeeRule */
    public function settings(int $org, string $operation, ?string $type = null): array
    {
        if ($operation === 'contribution' && in_array($type, ['welfare', 'medical', 'funeral'], true)) {
            return $this->normalize(null, $operation);
        }
        $overrides = DB::table('fee_rule_overrides')->where('organization_id', $org)->where('operation', $operation);
        if ($operation === 'ticket' && $type !== null) {
            $rule = (clone $overrides)->where(['scope' => 'event_type', 'scope_code' => $type])->first();
            if ($rule) {
                return $this->normalize($rule, $operation);
            }
        }
        $plan = app(Entitlements::class)->subscription($org)->code ?? 'payg';
        $rule = $overrides->where(['scope' => 'plan', 'scope_code' => $plan])->first()
            ?? DB::table('fee_rules')->where('organization_id', $org)->where('operation', $operation)->first();

        return $this->normalize($rule, $operation);
    }

    /**
     * @template TKey of array-key
     * @template TRecord of Model|\stdClass
     *
     * @param  Collection<TKey, TRecord>  $records
     * @return Collection<TKey, TRecord>
     */
    public function decorate(Collection $records, string $operation): Collection
    {
        $resolved = [];
        foreach ($records as $record) {
            $organizationId = $record instanceof Model ? $record->getAttribute('organization_id') : ($record->organization_id ?? null);
            if ((! is_int($organizationId) && (! is_string($organizationId) || ! ctype_digit($organizationId))) || (int) $organizationId < 1) {
                throw new \UnexpectedValueException('Checkout records must identify their organization.');
            }
            $recordType = $record instanceof Model ? $record->getAttribute('fee_type') : ($record->fee_type ?? null);
            $type = is_string($recordType) && $recordType !== '' ? $recordType : 'general';
            $key = $organizationId.':'.$type;
            $fee = $resolved[$key] ??= $this->settings((int) $organizationId, $operation, $type);
            if ($record instanceof Model) {
                $record->setAttribute('checkout_fee', $fee);
            } else {
                $record->checkout_fee = $fee;
            }
        }

        return $records;
    }

    /**
     * @param  FeeRule  $rule
     * @return FeeQuote
     */
    public function quote(int $principal, array $rule): array
    {
        if ($principal < 0 || $rule['minimum_minor'] < 0 || $rule['basis_points'] < 0) {
            throw new \InvalidArgumentException('Checkout amounts and rates must be non-negative.');
        }
        $fee = $principal === 0 ? 0 : min($principal, $this->engine->commission($principal, $rule['basis_points'], $rule['minimum_minor']));
        $paidByOrganizer = $rule['payer'] === 'organizer';
        if (! $paidByOrganizer && $principal > PHP_INT_MAX - $fee) {
            throw new \OverflowException('Checkout total exceeds the supported integer range.');
        }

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

    /** @param array<string, mixed> $data Request data checked by the validator before persistence. */
    public function set(Organization $organization, array $data): void
    {
        $data = Validator::make($data, [
            'operation' => ['required', Rule::in(self::OPERATIONS)],
            'basis_points' => 'required|integer|min:0|max:2500',
            'minimum_minor' => 'required|integer|min:0|max:100000',
            'payer' => 'required|in:buyer,organizer',
            'event_type' => ['nullable', Rule::in(self::EVENT_TYPES)],
            'plan' => 'nullable|string|max:60|alpha_dash:ascii',
        ])->validate();

        $type = $data['event_type'] ?? null;
        $plan = $data['plan'] ?? null;
        if (($type && ($plan || $data['operation'] !== 'ticket')) || ($plan && ! DB::table('plans')->where('code', $plan)->exists())) {
            throw ValidationException::withMessages(['scope' => __('Choose either an event type for tickets or a known plan.')]);
        }
        DB::transaction(function () use ($organization, $data, $type, $plan) {
            Organization::query()->whereKey($organization->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $keys = ['organization_id' => $organization->id, 'operation' => $data['operation']];
            $table = 'fee_rules';
            if ($type || $plan) {
                $table = 'fee_rule_overrides';
                $keys += ['scope' => $type ? 'event_type' : 'plan', 'scope_code' => $type ?? $plan];
            }
            $before = DB::table($table)->where($keys)->first();
            DB::table($table)->upsert([
                [...$keys, 'basis_points' => (int) $data['basis_points'], 'minimum_minor' => (int) $data['minimum_minor'],
                    'payer' => $data['payer'], 'created_at' => now(), 'updated_at' => now()],
            ], array_keys($keys), ['basis_points', 'minimum_minor', 'payer', 'updated_at']);
            $after = DB::table($table)->where($keys)->firstOrFail();
            $this->audit->record('checkout.fee_rule.changed', $table, $after->id, $before ? (array) $before : null,
                (array) $after, (int) $organization->id);
        }, 3);
    }

    /** @return FeeRule */
    private function normalize(?object $rule, string $operation): array
    {
        $payer = $rule->payer ?? 'buyer';
        if (! in_array($payer, ['buyer', 'organizer'], true)) {
            throw new \UnexpectedValueException('Stored checkout fee payer is invalid.');
        }

        return [
            'basis_points' => (int) ($rule->basis_points ?? ($operation === 'ticket' ? 500 : 0)),
            'minimum_minor' => (int) ($rule->minimum_minor ?? 0),
            'payer' => $payer,
        ];
    }
}
