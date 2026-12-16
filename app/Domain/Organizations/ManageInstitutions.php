<?php

namespace App\Domain\Organizations;

use App\Domain\Audit\AuditRecorder;
use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class ManageInstitutions
{
    public const PARENTS = [
        'university' => [],
        'campus' => ['university'],
        'college' => ['university', 'campus'],
        'department' => ['college'],
        'organization' => ['university', 'campus', 'college', 'department'],
    ];

    public const PLANS = [
        'core' => ['name' => 'Core', 'features' => Entitlements::CORE],
        'campus' => ['name' => 'Campus', 'features' => ['admin_seats' => 30, 'marketplace' => true, 'branding' => true]],
        'institution' => ['name' => 'Institution', 'features' => ['admin_seats' => 100, 'marketplace' => true, 'branding' => true]],
    ];

    public function __construct(private readonly AuditRecorder $audit) {}

    public function create(string $slug, string $name, string $type, ?string $parentSlug): Organization
    {
        Validator::make(compact('slug', 'name', 'type'), [
            'slug' => 'required|string|max:80|regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/|unique:organizations,slug',
            'name' => 'required|string|max:120',
            'type' => ['required', Rule::in(array_keys(self::PARENTS))],
        ])->validate();

        return DB::transaction(function () use ($slug, $name, $type, $parentSlug) {
            $parent = $parentSlug === null ? null : Organization::where('slug', $parentSlug)->where('status', 'active')->lockForUpdate()->first();
            $parents = self::PARENTS[$type];
            if ((! $parents && $parentSlug !== null) || ($parents && (! $parent || ! in_array($parent->type, $parents, true)))) {
                throw ValidationException::withMessages(['parent' => __('Select an active parent of the correct institutional type.')]);
            }
            $org = Organization::create(['slug' => $slug, 'name' => $name, 'type' => $type, 'parent_id' => $parent?->id, 'status' => 'active']);
            $this->audit->record('organization.created', Organization::class, $org->id, null, $org->only(['slug', 'type', 'parent_id']), (int) $org->id);

            return $org;
        }, 3);
    }

    public function setPlan(Organization $org, string $code, ?string $expires): void
    {
        Validator::make(compact('code', 'expires'), [
            'code' => ['required', Rule::in(array_keys(self::PLANS))],
            'expires' => 'nullable|date_format:Y-m-d|after:today|before:2038-01-01',
        ])->validate();
        $end = $expires === null ? null : CarbonImmutable::parse($expires, 'Africa/Dar_es_Salaam')->startOfDay()->utc();
        $definition = self::PLANS[$code];

        DB::transaction(function () use ($org, $code, $end, $definition) {
            Organization::query()->whereKey($org->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            DB::table('plans')->insertOrIgnore([
                'code' => $code, 'name' => $definition['name'], 'features' => json_encode($definition['features']),
                'active' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $plan = DB::table('plans')->where('code', $code)->where('active', true)->value('id');
            if (! $plan) {
                throw ValidationException::withMessages(['code' => __('That plan is inactive.')]);
            }
            $previous = app(Entitlements::class)->subscription((int) $org->id)?->code;
            DB::table('subscriptions')->where('organization_id', $org->id)->where('status', 'active')
                ->update(['status' => 'ended', 'ends_at' => now(), 'updated_at' => now()]);
            $id = DB::table('subscriptions')->insertGetId([
                'organization_id' => $org->id, 'plan_id' => $plan, 'status' => 'active',
                'starts_at' => now(), 'ends_at' => $end, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('subscription.plan.changed', 'subscription', $id, $previous ? ['plan' => $previous] : null, ['plan' => $code, 'expires_at' => $end], (int) $org->id);
        }, 3);
    }
}
