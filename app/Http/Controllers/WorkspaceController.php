<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Events\ModerateEvent;
use App\Domain\Ledger\LedgerLabels;
use App\Domain\Marketplace\MarketAccess;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Organizations\OrganizationBranding;
use App\Domain\Reporting\CampaignProgress;
use App\Models\Campaign;
use App\Models\Event;
use App\Models\Expense;
use App\Models\Handover;
use App\Models\Organization;
use App\Models\StudentVerification;
use App\Models\TicketCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class WorkspaceController extends Controller
{
    public function show(Request $request, Organization $organization, OrganizationAuthorization $authorization, MarketAccess $market, CampaignProgress $progress, OrganizationBranding $branding): InertiaResponse
    {
        $user = $this->authenticatedUser($request);
        $id = (int) $organization->id;
        abort_unless($organization->status === 'active' && DB::table('memberships')->where([
            'organization_id' => $id, 'user_id' => $user->id, 'status' => 'active',
        ])->exists(), 403);

        $allows = fn (string $permission) => $authorization->forOrganization($id, $user->id, $permission);
        $abilities = [
            'staff' => $user->hasVerifiedEmail() && $allows('staff.manage'),
            'events' => $allows('events.manage'),
            'campaigns' => $allows('campaigns.manage'),
            'scan' => $allows('tickets.scan'),
            'finance' => $allows('finance.view'),
            'expense' => $allows('expenses.request'),
            'decide' => $allows('expenses.decide'),
            'refund' => $allows('refunds.decide'),
            'review' => $allows('students.review'),
            'handover' => $allows('handovers.manage'),
        ];

        $events = Event::query()->where('organization_id', $id)->orderByDesc('starts_at');
        $handover = Handover::query()->where('organization_id', $id)
            ->where(fn ($q) => $q->where('from_user_id', $user->id)->orWhere('to_user_id', $user->id));
        $ledger = $abilities['finance'] ? DB::table('ledger_transactions as transactions')
            ->join('ledger_entries as entries', 'entries.ledger_transaction_id', '=', 'transactions.id')
            ->join('ledger_accounts as accounts', 'accounts.id', '=', 'entries.ledger_account_id')
            ->where('transactions.organization_id', $id)->where('accounts.organization_id', $id)
            ->orderByDesc('transactions.id')->orderBy('entries.id')->limit(40)
            ->get(['entries.id', 'accounts.name', 'entries.direction', 'entries.amount_minor', 'entries.currency', 'transactions.description', 'transactions.posted_at'])
            ->map(function ($row) {
                $row->name = LedgerLabels::account((string) $row->name);
                $row->description = LedgerLabels::description((string) $row->description);

                return $row;
            }) : [];

        return Inertia::render('Workspace', [
            'user' => $user->only(['id', 'name']),
            'organization' => $organization->only(['id', 'name', 'slug', 'type']),
            'brand' => $branding->display($organization),
            'canEditBrand' => $abilities['staff'] && $branding->canEdit($organization, $user),
            'abilities' => $abilities,
            'eventModeration' => ModerateEvent::required($id),
            'eventReviews' => $abilities['staff'] ? DB::table('event_review_requests as r')
                ->join('events as e', fn ($q) => $q->on('e.id', '=', 'r.event_id')->on('e.organization_id', '=', 'r.organization_id'))
                ->where(['r.organization_id' => $id, 'r.status' => 'pending', 'e.status' => 'pending_approval'])
                ->where('r.submitted_by', '!=', $user->id)->orderBy('r.id')->limit(50)
                ->get(['e.id', 'e.title', 'e.description', 'e.visibility', 'e.allow_guests', 'e.starts_at', 'e.cover_path'])
                ->map(fn ($row) => ['id' => $row->id, 'title' => $row->title, 'description' => $row->description,
                    'visibility' => $row->visibility, 'allow_guests' => (bool) $row->allow_guests, 'starts_at' => $row->starts_at, 'cover_available' => (bool) $row->cover_path]) : [],
            'marketplace' => $market->canBrowse($organization, $user),
            'events' => $abilities['events'] ? $events->with('ticketCategories')->withCount('eventSeats')->limit(50)->get()
                : ($abilities['scan'] ? $events->whereIn('status', ['published', 'registration_open', 'ongoing', 'closed'])->limit(50)->get(['id', 'title', 'status']) : []),
            'verifications' => $abilities['review'] ? StudentVerification::query()
                ->join('users', 'users.id', '=', 'student_verifications.user_id')->where('student_verifications.organization_id', $id)
                ->where('student_verifications.status', 'pending')->where('student_verifications.user_id', '!=', $user->id)
                ->orderBy('student_verifications.id')->limit(50)
                ->get(['student_verifications.id', 'student_verifications.student_number', 'users.name'])
                ->map(fn (StudentVerification $row) => ['id' => $row->id, 'student_number' => $row->student_number, 'name' => $row->getAttribute('name')]) : [],
            'campaignReviews' => $abilities['staff'] ? DB::table('campaign_reviews as r')
                ->join('campaigns as c', fn ($q) => $q->on('c.id', '=', 'r.campaign_id')->on('c.organization_id', '=', 'r.organization_id'))
                ->where(['r.organization_id' => $id, 'r.status' => 'pending', 'c.status' => 'pending_approval'])
                ->where('r.submitted_by', '!=', $user->id)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('audit_logs as a')
                    ->whereColumn('a.organization_id', 'c.organization_id')->whereRaw('a.entity_id = CAST(c.id AS CHAR)')
                    ->where(['a.entity_type' => Campaign::class, 'a.actor_id' => $user->id])
                    ->whereIn('a.action', ['campaign.created', 'campaign.updated']))
                ->orderBy('r.id')->limit(50)
                ->get(['c.id', 'c.title', 'c.description', 'c.fee_type', 'c.target_minor', 'c.fixed_amount_minor', 'c.currency', 'c.allow_anonymous',
                    DB::raw('c.deadline as deadline_utc')])
                ->map(function ($row) {
                    $row->deadline = $row->deadline_utc ? Carbon::parse($row->deadline_utc, 'UTC')->toISOString() : null;
                    unset($row->deadline_utc);

                    return $row;
                }) : [],
            'venueLayouts' => $abilities['events'] ? DB::table('venue_layouts as layouts')
                ->where('layouts.organization_id', $id)
                ->whereExists(fn ($q) => $q->selectRaw('1')->from('seats')->whereColumn('seats.venue_layout_id', 'layouts.id')->where('seats.active', true))
                ->orderByDesc('layouts.id')->limit(100)->get(['layouts.id', 'layouts.name', 'layouts.venue']) : [],
            'campaigns' => $abilities['campaigns'] ? $progress->forWorkspace($id) : [],
            'expenses' => $abilities['finance'] ? Expense::query()->where('organization_id', $id)
                ->withExists(['approvals as already_reviewed' => fn ($q) => $q->where('approver_id', $user->id)])
                ->latest()->limit(30)->get() : [],
            'latePayments' => $abilities['finance'] && app()->environment(['local', 'testing']) && config('unipass.payment_mode') === 'sandbox'
                ? DB::table('payment_intents as p')->where('p.organization_id', $id)->where('p.provider', 'sandbox')->where('p.status', 'review_required')
                    ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('refunds as r')->whereColumn('r.organization_id', 'p.organization_id')
                        ->whereColumn('r.payment_intent_id', 'p.id')->whereIn('r.status', ['requested', 'completed']))
                    ->orderBy('p.id')->limit(30)->get(['p.id', 'p.amount_minor', 'p.currency']) : [],
            'refunds' => $abilities['refund'] ? DB::table('refunds as r')->where('r.organization_id', $id)
                ->join('payment_intents as p', fn ($q) => $q->on('p.id', '=', 'r.payment_intent_id')->on('p.organization_id', '=', 'r.organization_id'))
                ->where('r.status', 'requested')->where('r.requested_by', '!=', $user->id)->oldest('r.created_at')
                ->limit(50)->get(['r.id', 'r.amount_minor', 'r.currency', 'r.created_at', 'p.status as payment_status']) : [],
            'ledger' => $ledger,
            'handovers' => $handover->latest()->limit(20)->get(),
            'successors' => $abilities['handover'] ? DB::table('memberships')->join('users', 'users.id', '=', 'memberships.user_id')
                ->where('memberships.organization_id', $id)->where('memberships.status', 'active')->where('users.id', '!=', $user->id)
                ->orderBy('users.name')->limit(100)->get(['users.id', 'users.name']) : [],
        ]);
    }

    public function seating(Request $request, Event $event, OrganizationAuthorization $authorization, AuditRecorder $audit): JsonResponse
    {
        abort_unless($authorization->forOrganization((int) $event->organization_id, $this->authenticatedUser($request)->id, 'events.manage'), 403);
        $data = $request->validate([
            'layout_id' => 'sometimes|required|integer|min:1|prohibits:count,seats_per_row',
            'count' => 'required_without:layout_id|integer|min:1|max:200',
            'seats_per_row' => 'sometimes|required|integer|min:1|max:200|lte:count',
        ]);

        return DB::transaction(function () use ($event, $data, $audit) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            abort_unless($event->status === 'draft' && ! $event->eventSeats()->exists(), 409, __('Only a draft without a layout can be assigned seats.'));
            $reused = isset($data['layout_id']);
            if ($reused) {
                $layout = DB::table('venue_layouts')->where(['id' => $data['layout_id'], 'organization_id' => $event->organization_id])->first(['id']);
                abort_unless($layout !== null, 404);
                $layoutId = (int) $layout->id;
                $seats = DB::table('seats')->where(['venue_layout_id' => $layoutId, 'active' => true])->orderBy('id')->limit(201)->pluck('id');
                abort_unless($seats->count() >= 1 && $seats->count() <= 200, 422, __('Choose a layout with 1 to 200 active seats.'));
                $seatIds = $seats->map(fn ($id) => (int) $id)->all();
            } else {
                $perRow = (int) ($data['seats_per_row'] ?? $data['count']);
                $layoutId = DB::table('venue_layouts')->insertGetId([
                    'organization_id' => $event->organization_id, 'name' => $event->title,
                    'venue' => $event->venue ?? 'Campus', 'layout' => json_encode(['type' => 'numbered', 'count' => $data['count'], 'seats_per_row' => $perRow]),
                ]);
                $seatIds = [];
                for ($i = 1; $i <= $data['count']; $i++) {
                    $seatIds[] = DB::table('seats')->insertGetId(['venue_layout_id' => $layoutId, 'label' => 'Seat '.$i,
                        'row_code' => sprintf('%03d', intdiv($i - 1, $perRow) + 1), 'row_position' => (($i - 1) % $perRow) + 1]);
                }
            }
            $count = count($seatIds);
            abort_if($event->capacity && $count > $event->capacity, 422, __('Seat count exceeds event capacity.'));
            foreach ($seatIds as $seatId) {
                $event->eventSeats()->create(['seat_id' => $seatId, 'status' => 'available']);
            }
            $audit->record('event.seating.assigned', Event::class, $event->id, null, [
                'venue_layout_id' => $layoutId, 'seats' => $count, 'reused' => $reused,
            ], (int) $event->organization_id);

            return response()->json(['seats' => $count, 'layout_id' => $layoutId], 201);
        }, 3);
    }

    public function category(Request $request, Event $event, OrganizationAuthorization $authorization, AuditRecorder $audit): JsonResponse
    {
        abort_unless($authorization->forOrganization((int) $event->organization_id, $this->authenticatedUser($request)->id, 'events.manage'), 403);
        $data = $request->validate([
            'name' => 'required|string|max:100', 'price_minor' => 'required|integer|min:0|max:100000000',
            'inventory' => 'required|integer|min:1|max:100000', 'per_order_limit' => 'required|integer|min:1|max:50|lte:inventory',
        ]);

        return DB::transaction(function () use ($request, $event, $data, $audit) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            abort_if(in_array($event->status, ['pending_approval', 'completed', 'cancelled'], true), 409, __('This event is under review or closed.'));
            abort_if($event->capacity && $event->ticketCategories()->sum('inventory') + (int) $data['inventory'] > $event->capacity, 422, __('Ticket inventory would exceed event capacity.'));
            $category = $event->ticketCategories()->create([...$data, ...$this->salesWindow($request, $event), 'currency' => $event->currency]);
            $audit->record('ticket.category.created', TicketCategory::class, $category->id, null, $category->toArray(), (int) $event->organization_id);

            return response()->json($category, 201);
        });
    }

    public function categorySalesWindow(Request $request, Event $event, TicketCategory $category, OrganizationAuthorization $authorization, AuditRecorder $audit): JsonResponse
    {
        abort_unless($authorization->forOrganization((int) $event->organization_id, $this->authenticatedUser($request)->id, 'events.manage'), 403);
        abort_unless($category->event_id === $event->id, 404);

        return DB::transaction(function () use ($request, $event, $category, $audit) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            abort_unless($event->status === 'draft', 409, __('Sales windows can only be edited before publication.'));
            $category = $event->ticketCategories()->lockForUpdate()->findOrFail($category->id);
            $before = $category->only(['sales_start', 'sales_end']);
            $category->update($this->salesWindow($request, $event));
            $audit->record('ticket.category.sales_window_changed', TicketCategory::class, $category->id, $before, $category->only(['sales_start', 'sales_end']), (int) $event->organization_id);

            return response()->json($category);
        });
    }

    /** @return array{sales_start: ?Carbon, sales_end: ?Carbon} */
    private function salesWindow(Request $request, Event $event): array
    {
        $data = $request->validate(['sales_start' => 'nullable|date', 'sales_end' => 'nullable|date']);
        $start = isset($data['sales_start']) ? Carbon::parse($data['sales_start'])->utc() : null;
        $end = isset($data['sales_end']) ? Carbon::parse($data['sales_end'])->utc() : null;
        if ($start && $start->greaterThanOrEqualTo($event->ends_at)) {
            throw ValidationException::withMessages(['sales_start' => __('Ticket sales must open before the event ends.')]);
        }
        if ($end && ($end->greaterThan($event->ends_at) || ($start && $end->lessThanOrEqualTo($start)))) {
            throw ValidationException::withMessages(['sales_end' => __('Ticket sales must close after they open and no later than the event end.')]);
        }

        return ['sales_start' => $start, 'sales_end' => $end];
    }
}
