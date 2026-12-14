<?php

namespace App\Domain\Marketplace;

use App\Domain\Organizations\Entitlements;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class MarketAccess
{
    public function __construct(private Entitlements $entitlements, private OrganizationAuthorization $auth) {}

    public function canBrowse(Organization $org, User $user): bool
    {
        return $org->status === 'active' && $user->hasVerifiedEmail()
            && $this->entitlements->features((int) $org->id)['marketplace'] === true
            && DB::table('memberships')->where(['organization_id' => $org->id, 'user_id' => $user->id, 'status' => 'active'])->exists();
    }

    public function canModerate(Organization $org, User $user): bool
    {
        return $this->canBrowse($org, $user) && $this->auth->forOrganization((int) $org->id, (int) $user->id, 'marketplace.moderate');
    }
}
