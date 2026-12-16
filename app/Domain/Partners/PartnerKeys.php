<?php

namespace App\Domain\Partners;

use App\Domain\Audit\AuditRecorder;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class PartnerKeys
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function issue(Organization $organization, string $label, int $days): string
    {
        Validator::make(compact('label', 'days'), [
            'label' => 'required|string|max:120',
            'days' => 'required|integer|min:1|max:180',
        ])->validate();

        return DB::transaction(function () use ($organization, $label, $days) {
            Organization::query()->whereKey($organization->id)->where('status', 'active')->lockForUpdate()->firstOrFail();
            $id = (string) Str::ulid();
            $secret = bin2hex(random_bytes(32));
            DB::table('partner_keys')->insert([
                'organization_id' => $organization->id, 'public_id' => $id, 'label' => $label,
                'secret_hash' => hash('sha256', $secret), 'created_at' => now(), 'expires_at' => now()->addDays($days),
            ]);
            $this->audit->record('partner.key.issued', 'partner_key', $id, null, ['label' => $label, 'expires_in_days' => $days], (int) $organization->id);

            return 'up1_'.$id.'.'.$secret;
        }, 3);
    }

    public function revoke(Organization $organization, string $id): void
    {
        DB::transaction(function () use ($organization, $id) {
            $key = DB::table('partner_keys')->where('organization_id', $organization->id)->where('public_id', $id)->lockForUpdate()->first();
            abort_unless($key !== null, 404, __('Unknown key for this organization.'));
            if ($key->revoked_at === null) {
                DB::table('partner_keys')->where('organization_id', $organization->id)->where('id', $key->id)->update(['revoked_at' => now()]);
                $this->audit->record('partner.key.revoked', 'partner_key', $id, null, null, (int) $organization->id);
            }
        }, 3);
    }

    public function matches(?string $token, int $organization): bool
    {
        if ($token === null || ! preg_match('/^up1_([0-9A-HJKMNP-TV-Z]{26})\.([a-f0-9]{64})$/D', $token, $parts)) {
            return false;
        }
        $hash = DB::table('partner_keys as k')->join('organizations as o', 'o.id', '=', 'k.organization_id')
            ->where('k.public_id', $parts[1])->where('k.organization_id', $organization)->where('o.status', 'active')
            ->whereNull('k.revoked_at')->where('k.expires_at', '>', now())->value('k.secret_hash');

        return $hash && hash_equals($hash, hash('sha256', $parts[2]));
    }
}
