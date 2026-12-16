<?php

namespace App\Http\Middleware;

use App\Domain\Organizations\TenantContext;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RequireOrganization
{
    public function handle(Request $request, Closure $next): mixed
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $id = filter_var($request->route('organization'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_unless($id !== false, 404);
        abort_unless(DB::table('memberships')->join('organizations', 'organizations.id', '=', 'memberships.organization_id')->where('memberships.organization_id', $id)->where('memberships.user_id', $user->id)->where('memberships.status', 'active')->where('organizations.status', 'active')->exists(), 403);
        $context = app(TenantContext::class);
        $context->activate($id);
        try {
            return $next($request);
        } finally {
            $context->clear();
        }
    }
}
