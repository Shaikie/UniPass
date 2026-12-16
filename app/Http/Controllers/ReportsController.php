<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Payments\SandboxCheckoutSettlement;
use App\Domain\Reporting\ReportDownload;
use App\Models\Organization;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ReportsController extends Controller
{
    public function __invoke(Request $request, Organization $organization, OrganizationAuthorization $authorization, ReportDownload $download): Response
    {
        $actor = $request->user();
        abort_if($actor === null, 401);
        $org = (int) $organization->id;
        $can = fn (string $permission): bool => $authorization->forOrganization($org, (int) $actor->id, $permission);
        $finance = $can('finance.view');
        abort_unless($finance || $can('events.manage'), 403);

        $values = $request->validate(['from' => 'sometimes|required|date_format:Y-m-d', 'to' => 'sometimes|required|date_format:Y-m-d', 'format' => 'sometimes|in:csv,pdf,xlsx']);
        $today = CarbonImmutable::today('Africa/Dar_es_Salaam');
        $first = CarbonImmutable::parse($values['from'] ?? $today->subDays(29)->toDateString(), $today->timezone);
        $last = CarbonImmutable::parse($values['to'] ?? $today->toDateString(), $today->timezone);
        if ($last->lt($first) || $last->gt($first->addDays(365)) || $first->year < 2000 || $last->year > 2037) {
            throw ValidationException::withMessages(['to' => __('reports.range')]);
        }
        $period = [$first->utc(), $last->addDay()->utc()];
        $window = static fn (Builder $query, string|Expression $column): Builder => $query->where($column, '>=', $period[0])->where($column, '<', $period[1]);
        $tickets = $window(DB::table('tickets')->where('organization_id', $org), 'created_at')
            ->groupBy('event_id')->selectRaw('event_id, COUNT(*) AS issued');
        $attendance = $window(DB::table('checkins')->where('organization_id', $org)->where('result', 'valid'), 'scanned_at')
            ->groupBy('event_id')->selectRaw('event_id, COUNT(DISTINCT ticket_id) AS attended');
        $events = DB::table('events as e')->where('e.organization_id', $org)
            ->leftJoinSub($tickets, 'sales', 'sales.event_id', '=', 'e.id')
            ->leftJoinSub($attendance, 'gate', 'gate.event_id', '=', 'e.id')
            ->where(fn ($q) => $q->whereNotNull('sales.issued')->orWhereNotNull('gate.attended'))
            ->orderBy('e.title')->orderBy('e.id')
            ->selectRaw('e.title, COALESCE(sales.issued,0) AS issued, COALESCE(gate.attended,0) AS attended');
        $metrics = null;
        if ($finance) {
            $payments = $window(DB::table('payment_intents')->where('organization_id', $org)
                ->whereIn('status', ['confirmed', 'refunded'])->where('provider', 'sandbox')->where('currency', 'TZS'), DB::raw('COALESCE(confirmed_at, created_at)'));
            $refunds = $window(DB::table('refunds as r')->join('payment_intents as p', 'p.id', '=', 'r.payment_intent_id')
                ->where('r.organization_id', $org)->where('p.organization_id', $org)->where('r.status', 'completed')
                ->where('p.provider', 'sandbox')->where('r.currency', 'TZS'), DB::raw('COALESCE(r.decided_at, r.created_at)'));
            $approved = $window(DB::table('expenses as e')->join('expense_approvals as a', 'a.expense_id', '=', 'e.id')
                ->where('e.organization_id', $org)->where('e.status', 'approved')
                ->where('a.decision', 'approved')->whereColumn('a.stage', 'e.required_approvals')->where('e.currency', 'TZS'), 'a.decided_at');
            $metrics = [
                'Ticket payments' => (int) (clone $payments)->whereNotNull('order_id')->sum('amount_minor'),
                'Contributions' => (int) (clone $payments)->whereNotNull('contribution_id')->sum('amount_minor'),
                'Refunds' => (int) (clone $refunds)->whereIn('p.status', ['confirmed', 'refunded'])->sum('r.amount_minor'),
                'Late payment compensation (not booked proceeds)' => (int) $refunds->where('p.status', 'compensated')->sum('r.amount_minor'),
                'Approved expenses (not disbursements)' => (int) $approved->sum('e.amount_minor'),
            ];
        }

        if (isset($values['format'])) {
            $rows = static function () use ($events, $metrics, $first, $last): \Generator {
                yield [__('reports.from'), __('reports.to'), __('reports.mode')];
                yield [$first->toDateString(), $last->toDateString(), __('reports.sandbox')];
                if ($metrics !== null) {
                    yield [__('reports.metric'), 'TZS'];
                    foreach ($metrics as $label => $amount) {
                        yield [__('reports.labels.'.$label), $amount];
                    }
                }
                yield [__('reports.event'), __('reports.issued'), __('reports.attended')];
                foreach ($events->cursor() as $event) {
                    yield [$event->title, (int) $event->issued, (int) $event->attended];
                }
            };
            $format = $values['format'];

            return $download->render($format, 'unipass-report-'.$first->toDateString().'-'.$last->toDateString().'.'.$format, $rows(), __('reports.title'));
        }

        $response = Inertia::render('Reports', [
            'user' => $actor->only(['name']),
            'organization' => $organization->only(['id', 'name']),
            'from' => $first->toDateString(),
            'to' => $last->toDateString(),
            'events' => $events->paginate(30)->withQueryString(),
            'metrics' => $metrics,
            'sandboxSettlements' => $finance && SandboxCheckoutSettlement::enabled() ? DB::table('sandbox_checkout_settlements')
                ->where('organization_id', $org)->latest('id')->limit(30)->get(['id', 'reference', 'amount_minor', 'provider_fee_minor', 'status', 'requested_by', 'from_date', 'to_date', 'scope']) : null,
            'canDecideSettlement' => $finance && $can('refunds.decide'),
            'actorId' => $actor->id,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
