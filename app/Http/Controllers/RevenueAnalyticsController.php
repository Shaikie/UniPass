<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Organization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

final class RevenueAnalyticsController extends Controller
{
    public function platform(Request $request): InertiaResponse
    {
        $user = $this->authenticatedUser($request);
        abort_unless($user->hasVerifiedEmail() && $user->mfa_enabled_at
            && (int) $request->session()->get(MfaController::RECENT) === (int) $user->id
            && DB::table('platform_finance_access')->where('user_id', $user->id)->exists(), 403);

        // The ledger is the authority for earned commission, not pending payments
        // or organizer settlements. Keep currencies separate.
        $posted = DB::table('ledger_entries as e')
            ->join('ledger_accounts as a', 'a.id', '=', 'e.ledger_account_id')
            ->join('ledger_transactions as t', 't.id', '=', 'e.ledger_transaction_id')
            ->whereColumn('a.organization_id', 't.organization_id')->whereColumn('a.currency', 'e.currency')
            ->where('a.code', 'PLATFORM_REVENUE')->groupBy('e.currency')->orderBy('e.currency')
            ->selectRaw("e.currency, SUM(CASE WHEN e.direction = 'credit' THEN e.amount_minor ELSE 0 END) as earned,
                SUM(CASE WHEN e.direction = 'debit' THEN e.amount_minor ELSE 0 END) as reversed,
                SUM(CASE WHEN e.direction = 'credit' THEN CAST(e.amount_minor AS DECIMAL(30,0))
                    ELSE -CAST(e.amount_minor AS DECIMAL(30,0)) END) as net")->get()->map(fn ($row) => [
                'currency' => $row->currency, 'earned' => (string) $row->earned, 'reversed' => (string) $row->reversed, 'net' => (string) $row->net,
            ]);
        $pending = DB::table('payment_intents')->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->groupBy('currency')->orderBy('currency')->selectRaw('currency, SUM(fee_minor) as quoted')->get()->map(fn ($row) => ['currency' => $row->currency, 'quoted' => (string) $row->quoted]);

        return Inertia::render('PlatformRevenue', ['user' => $user->only('name'), 'posted' => $posted, 'pending' => $pending]);
    }

    public function tenant(Request $request, Organization $organization, OrganizationAuthorization $authorization): InertiaResponse
    {
        $org = (int) $organization->id;
        $user = $this->authenticatedUser($request);
        abort_unless($authorization->forOrganization($org, (int) $user->id, 'events.manage')
            || $authorization->forOrganization($org, (int) $user->id, 'finance.view'), 403);
        $sales = DB::table('tickets')->where('organization_id', $org)->groupBy('event_id')
            ->selectRaw("event_id, COUNT(*) AS issued, SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled");
        $checkins = DB::table('checkins')->where('organization_id', $org)->where('result', 'valid')
            ->groupBy('event_id')->selectRaw('event_id, COUNT(DISTINCT ticket_id) AS attended');
        $events = DB::table('events as e')->where('e.organization_id', $org)
            ->leftJoinSub($sales, 'sales', 'sales.event_id', '=', 'e.id')
            ->leftJoinSub($checkins, 'gate', 'gate.event_id', '=', 'e.id')
            ->orderByDesc('e.starts_at')->orderByDesc('e.id')->limit(50)
            ->selectRaw('e.id, e.title, e.status, e.capacity, COALESCE(sales.issued,0) AS issued, COALESCE(sales.cancelled,0) AS cancelled, COALESCE(gate.attended,0) AS attended')->get();

        return Inertia::render('TenantAnalytics', ['user' => $user->only('name'), 'organization' => $organization->only('id', 'name'), 'events' => $events]);
    }
}
