<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Checkin\ScanTicket;
use App\Domain\Contributions\MakeContribution;
use App\Domain\Contributions\ManageCampaigns;
use App\Domain\Contributions\RunSandboxRecurringContributions;
use App\Domain\Events\ManageEvents;
use App\Domain\Expenses\ApproveExpense;
use App\Domain\Expenses\RequestExpense;
use App\Domain\Fees\CheckoutFees;
use App\Domain\Handover\TransferLeadership;
use App\Domain\Identity\AccountMfa;
use App\Domain\Notifications\NoticeText;
use App\Domain\Notifications\NotifyUser;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Domain\Organizations\OrganizationBranding;
use App\Domain\Payments\RefundPayment;
use App\Domain\Seating\HoldSeat;
use App\Domain\Ticketing\EventTicketAccess;
use App\Domain\Ticketing\HoldTickets;
use App\Domain\Ticketing\PurchaseTicket;
use App\Domain\Ticketing\WalletCredential;
use App\Models\Campaign;
use App\Models\Event;
use App\Models\Organization;
use App\Models\PaymentIntent;
use App\Models\Refund;
use App\Models\Reservation;
use App\Models\StudentVerification;
use App\Models\Ticket;
use App\Models\TicketCategory;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

class PlatformController extends Controller
{
    public function loginPage(): InertiaResponse
    {
        return Inertia::render('Login', ['googleAvailable' => GoogleAccessController::available()]);
    }

    public function registerPage(): InertiaResponse
    {
        return Inertia::render('Register');
    }

    public function home(CheckoutFees $fees, EventTicketAccess $access, OrganizationBranding $branding): InertiaResponse
    {
        $events = $fees->decorate(Event::query()->whereIn('status', ['published', 'registration_open', 'ongoing'])->where('visibility', 'public')->where('ends_at', '>', now())->whereExists(fn ($q) => $q->selectRaw('1')->from('organizations')->whereColumn('organizations.id', 'events.organization_id')->where('organizations.status', 'active'))->withExists('eventSeats as assigned_seating')->with(['ticketCategories' => fn ($q) => $q->where('active', true)])->orderBy('starts_at')->limit(12)->get(), 'ticket');
        $user = Auth::user();
        if ($user instanceof User) {
            $statuses = DB::table('memberships')->where('user_id', $user->id)
                ->whereIn('organization_id', $events->pluck('organization_id')->unique()->all())->pluck('status', 'organization_id');
            foreach ($events as $event) {
                $status = $statuses->get($event->organization_id);
                $event->setAttribute('ticket_access', $access->admission($event, $user, is_string($status) ? $status : null));
            }
        }

        return Inertia::render('Welcome', [
            'tagline' => __('messages.tagline'),
            'signedIn' => Auth::check(),
            'sandboxAutoEnabled' => RunSandboxRecurringContributions::enabled() && Auth::user()?->hasVerifiedEmail() === true,
            'events' => $branding->decorate($events),
            'campaigns' => $fees->decorate(Campaign::query()->where('status', 'published')->where(fn ($q) => $q->whereNull('deadline')->orWhere('deadline', '>', now()))->withSum(['contributions as raised_minor' => fn ($q) => $q->where('status', 'confirmed')], DB::raw('amount_minor - refunded_principal_minor'))->latest()->limit(12)->get(), 'contribution'),
        ]);
    }

    public function events(): JsonResponse
    {
        return response()->json(Event::query()->whereIn('status', ['published', 'registration_open', 'ongoing'])->where('visibility', 'public')->where('ends_at', '>', now())->whereExists(fn ($q) => $q->selectRaw('1')->from('organizations')->whereColumn('organizations.id', 'events.organization_id')->where('organizations.status', 'active'))->withExists('eventSeats as assigned_seating')->with(['ticketCategories' => fn ($q) => $q->where('active', true)])->orderBy('starts_at')->paginate(20));
    }

    public function campaigns(): JsonResponse
    {
        return response()->json(Campaign::query()->where('status', 'published')->where(fn ($q) => $q->whereNull('deadline')->orWhere('deadline', '>', now()))->withSum(['contributions as raised_minor' => fn ($q) => $q->where('status', 'confirmed')], DB::raw('amount_minor - refunded_principal_minor'))->latest()->paginate(20));
    }

    public function login(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required|string']);
        if (! Auth::once($data)) {
            return back()->withErrors(['email' => __('Invalid credentials.')]);
        }
        $account = $this->authenticatedUser($request);
        $request->session()->regenerate();
        $request->session()->forget([MfaController::RECENT, MfaController::CHALLENGE]);
        if ($account->mfa_enabled_at) {
            $request->session()->put(MfaController::CHALLENGE, [
                'id' => $account->id, 'credential' => AccountMfa::credentialFingerprint($account),
                'expires' => now()->addMinutes(5)->getTimestamp(),
            ]);

            Auth::guard()->forgetUser();

            return redirect()->route('mfa.challenge');
        }
        Auth::login($account, $request->boolean('remember'));
        app(AuditRecorder::class)->record('account.login', User::class, (int) $account->id);

        return redirect()->intended('/dashboard');
    }

    public function register(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120', 'email' => 'required|email|max:255|unique:users,email', 'password' => 'required|string|min:12|max:72|confirmed']);
        $user = User::create($data);
        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/dashboard');
    }

    public function logout(Request $request): RedirectResponse
    {
        app(AuditRecorder::class)->record('account.logout', User::class, (int) Auth::id());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    public function submitStudentVerification(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_id' => 'required|integer|min:1',
            'student_number' => 'required|string|max:120',
        ]);
        $organization = Organization::query()->where('status', 'active')->whereIn('type', ['university', 'college'])->whereKey((int) $data['organization_id'])->firstOrFail();

        $verification = DB::transaction(function () use ($data, $organization, $request) {
            $user = User::query()->lockForUpdate()->findOrFail($this->authenticatedUser($request)->id);
            abort_if($user->studentVerifications()->where('organization_id', $organization->id)->whereIn('status', ['pending', 'approved'])->exists(), 409, __('You already have a pending or approved request for this organization.'));

            return $user->studentVerifications()->create([...$data, 'institution' => $organization->name, 'status' => 'pending']);
        });

        return response()->json($verification, 201);
    }

    public function studentVerificationStatus(): JsonResponse
    {
        return response()->json($this->authenticatedUser(request())->studentVerifications()->latest()->paginate(20));
    }

    public function reviewStudentVerification(Request $request, StudentVerification $verification, OrganizationAuthorization $authorization): JsonResponse
    {
        $reviewer = $this->authenticatedUser($request);
        abort_unless($verification->organization_id && $authorization->forOrganization((int) $verification->organization_id, $reviewer->id, 'students.review'), 403);
        abort_if((int) $verification->user_id === $reviewer->id, 403, __('You cannot review your own request.'));
        $data = $request->validate(['status' => 'required|in:approved,rejected', 'review_note' => 'nullable|string|max:1000']);

        return DB::transaction(function () use ($verification, $reviewer, $data) {
            $verification = StudentVerification::query()->lockForUpdate()->findOrFail($verification->id);
            abort_unless($verification->status === 'pending', 409, __('This request has already been reviewed.'));
            $verification->update([...$data, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now()]);
            if ($data['status'] === 'approved') {
                DB::table('memberships')->insertOrIgnore(['organization_id' => $verification->organization_id, 'user_id' => $verification->user_id, 'status' => 'active']);
            }

            return response()->json($verification->fresh());
        });
    }

    public function purchase(Request $request, TicketCategory $category, PurchaseTicket $purchase): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $category->loadMissing('event');
        app(EventTicketAccess::class)->authorize($category->event, $this->authenticatedUser($request));
        $data = $request->validate(['quantity' => 'required|integer|min:1|max:50', 'hold_key' => 'nullable|string|max:40', 'seat_hold_key' => 'nullable|string|max:40', 'promo_code' => 'nullable|string|regex:/^[a-zA-Z0-9_-]{3,32}$/D', 'expected_total_minor' => 'sometimes|integer|min:0|max:10000000000']);
        $key = $request->header('Idempotency-Key') ?: $request->input('idempotency_key');
        abort_if(! is_string($key) || $key === '' || strlen($key) > 120, 422, __('Idempotency-Key is required.'));

        $order = $purchase->execute((int) Auth::id(), $category, (int) $data['quantity'], $key, $data['hold_key'] ?? null, $data['seat_hold_key'] ?? null, $data['expected_total_minor'] ?? null, $data['promo_code'] ?? null);

        return response()->json($order, $order->status === 'pending' ? 202 : 201);
    }

    public function reserve(Request $request, TicketCategory $category, HoldTickets $hold): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $category->loadMissing('event');
        app(EventTicketAccess::class)->authorize($category->event, $this->authenticatedUser($request));
        $data = $request->validate(['quantity' => 'required|integer|min:1|max:50']);

        return response()->json($hold->execute((int) Auth::id(), $category, (int) $data['quantity']), 201);
    }

    public function scan(Request $request, Event $event, ScanTicket $scanner): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        abort_unless(app(OrganizationAuthorization::class)->forOrganization((int) $event->organization_id, (int) Auth::id(), 'tickets.scan'), 403);
        $data = $request->validate(['public_id' => 'required|string', 'token' => 'nullable|string|max:300', 'gate' => 'nullable|string|max:80']);

        return response()->json(['result' => $scanner->execute($event->organization_id, $event->id, $data['public_id'], $this->authenticatedUser($request)->id, $data['gate'] ?? null, $data['token'] ?? null)]);
    }

    public function contribute(Request $request, Campaign $campaign, MakeContribution $contribute): JsonResponse
    {
        $data = $request->validate(['amount_minor' => 'required|integer|min:1|max:100000000', 'anonymous' => 'sometimes|boolean', 'expected_total_minor' => 'sometimes|integer|min:1|max:200000000']);
        $key = $request->header('Idempotency-Key') ?: $request->input('idempotency_key');
        abort_if(! is_string($key) || $key === '' || strlen($key) > 120, 422, __('Idempotency-Key is required.'));

        return response()->json($contribute->execute($campaign, $this->authenticatedUser($request)->id, (int) $data['amount_minor'], (bool) ($data['anonymous'] ?? false), $key, $data['expected_total_minor'] ?? null), 201);
    }

    public function refund(Request $request, PaymentIntent $payment, RefundPayment $refund): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['amount_minor' => 'sometimes|integer|min:1', 'ticket_codes' => 'sometimes|array|list|min:1|max:50', 'ticket_codes.*' => 'required|ulid|distinct']);

        $key = $request->header('Idempotency-Key');
        abort_if($key !== null && ! preg_match('/^[a-zA-Z0-9_-]{1,80}$/D', $key), 422, __('Invalid refund idempotency key.'));

        return response()->json($refund->request((int) Auth::id(), $payment, $data['amount_minor'] ?? null, $key, $data['ticket_codes'] ?? []), 201);
    }

    public function refundLate(Request $request, PaymentIntent $payment, RefundPayment $refund): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:5|max:300']);

        return response()->json($refund->requestLate((int) $this->authenticatedUser($request)->id, $payment, $data['reason']), 201);
    }

    public function decideRefund(Request $request, Refund $refund, RefundPayment $action): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|in:approved,rejected']);

        return response()->json($action->decide((int) $this->authenticatedUser($request)->id, $refund, $data['decision'] === 'approved'));
    }

    public function requestExpense(Request $request, RequestExpense $requestExpense): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['organization_id' => 'required|integer|min:1', 'description' => 'required|string|max:255', 'amount_minor' => 'required|integer|min:1', 'currency' => 'sometimes|in:TZS']);

        return response()->json($requestExpense->execute((int) $data['organization_id'], (int) Auth::id(), $data['description'], (int) $data['amount_minor'], $data['currency'] ?? 'TZS'), 201);
    }

    public function approveExpense(Request $request, int $expense, ApproveExpense $approveExpense): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['decision' => 'required|in:approved,rejected', 'note' => 'nullable|string|max:1000']);

        return response()->json($approveExpense->execute($expense, (int) Auth::id(), $data['decision'], $data['note'] ?? null));
    }

    public function createHandover(Request $request, TransferLeadership $transfer): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['organization_id' => 'required|integer|min:1', 'to_user_id' => 'required|integer|min:1', 'payload' => 'sometimes|array']);

        return response()->json($transfer->create((int) $data['organization_id'], (int) Auth::id(), (int) $data['to_user_id'], $data['payload'] ?? []), 201);
    }

    public function acceptHandover(int $handover, TransferLeadership $transfer): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($transfer->accept($handover, (int) Auth::id()));
    }

    public function notifications(): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json(UserNotification::query()->where('user_id', Auth::id())->latest()->paginate(30)
            ->through(NoticeText::forDisplay(...)))->header('Cache-Control', 'private, no-store');
    }

    public function readNotification(string $notification, NotifyUser $notify): Response
    {
        abort_unless(Auth::check(), 401);
        $notify->markRead((int) Auth::id(), $notification);

        return response()->noContent();
    }

    public function notificationSettings(Request $request): InertiaResponse
    {
        return Inertia::render('NoticePreferences', [
            'user' => $this->authenticatedUser($request)->only('name'),
            'preferences' => DB::table('notification_preferences')->where('user_id', $this->authenticatedUser($request)->id)
                ->pluck('enabled', 'channel')->map(fn ($value) => (bool) $value),
        ]);
    }

    public function notificationPreference(Request $request, NotifyUser $notify): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['channel' => 'required|in:in_app,email,sms,push', 'enabled' => 'required|boolean']);
        $notify->setPreference((int) Auth::id(), $data['channel'], (bool) $data['enabled']);

        return response()->json(['channel' => $data['channel'], 'enabled' => (bool) $data['enabled']]);
    }

    private function assertSeatAccess(Event $event, User $user): void
    {
        abort_unless($event->visibility !== 'private' && $event->ends_at->isFuture() &&
            in_array($event->status, ['published', 'registration_open'], true), 404);
        app(EventTicketAccess::class)->authorize($event, $user);
    }

    public function availableSeats(Request $request, Event $event): JsonResponse
    {
        $this->assertSeatAccess($event, $this->authenticatedUser($request));
        $seats = DB::table('event_seats as e')->join('seats as s', 's.id', '=', 'e.seat_id')
            ->where(['e.event_id' => $event->id, 'e.status' => 'available', 's.active' => true])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('seat_holds as h')->whereColumn('h.event_seat_id', 'e.id')->where('h.status', 'held')->where('h.expires_at', '>', now()))
            ->orderBy('e.id')->limit(200)->get(['s.id', 's.label']);

        return response()->json(['seats' => $seats]);
    }

    public function holdSeat(Request $request, Event $event, HoldSeat $holdSeat): JsonResponse
    {
        $this->assertSeatAccess($event, $this->authenticatedUser($request));
        $data = $request->validate(['seat_id' => 'required|integer|min:1']);

        return response()->json($holdSeat->execute((int) $event->id, (int) $data['seat_id'], $this->authenticatedUser($request)->id), 201);
    }

    public function createEvent(Request $request, ManageEvents $events): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['fee_type' => 'sometimes|in:general,academic,social,sport,fundraising', 'organization_id' => 'required|integer|min:1', 'title' => 'required|string|max:180', 'slug' => 'required|alpha_dash:ascii|max:180', 'description' => 'nullable|string', 'venue' => 'nullable|string|max:180', 'starts_at' => 'required|date', 'ends_at' => 'required|date|after:starts_at', 'visibility' => 'sometimes|in:public,private,restricted', 'allow_guests' => 'sometimes|boolean', 'capacity' => 'nullable|integer|min:1', 'currency' => 'sometimes|in:TZS']);

        $event = $events->create((int) $data['organization_id'], $this->authenticatedUser($request)->id, [
            'slug' => $request->string('slug')->toString(),
            'title' => $request->string('title')->toString(),
            'starts_at' => (string) $data['starts_at'],
            'ends_at' => (string) $data['ends_at'],
            'fee_type' => $data['fee_type'] ?? 'general',
            'description' => $data['description'] ?? null,
            'venue' => $data['venue'] ?? null,
            'visibility' => $data['visibility'] ?? 'public',
            'allow_guests' => (bool) ($data['allow_guests'] ?? false),
            'capacity' => isset($data['capacity']) ? (int) $data['capacity'] : null,
            'currency' => $data['currency'] ?? 'TZS',
        ]);

        return response()->json($event, 201);
    }

    public function updateEvent(Request $request, Event $event, ManageEvents $events): JsonResponse
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['fee_type' => 'sometimes|in:general,academic,social,sport,fundraising', 'title' => 'sometimes|string|max:180', 'description' => 'nullable|string', 'venue' => 'nullable|string|max:180', 'starts_at' => 'sometimes|date', 'ends_at' => 'sometimes|date', 'visibility' => 'sometimes|in:public,private,restricted', 'allow_guests' => 'sometimes|boolean', 'capacity' => 'nullable|integer|min:1']);

        if (array_key_exists('allow_guests', $data)) {
            $data['allow_guests'] = (bool) $data['allow_guests'];
        }

        return response()->json($events->update($event, (int) Auth::id(), $data));
    }

    public function publishEvent(Event $event, ManageEvents $events): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($events->publish($event, (int) Auth::id()));
    }

    public function createCampaign(Request $request, ManageCampaigns $campaigns): JsonResponse
    {
        $data = $this->campaignInput($request, true);

        return response()->json($campaigns->create((int) $data['organization_id'], $this->authenticatedUser($request)->id, $data), 201);
    }

    public function updateCampaign(Request $request, Campaign $campaign, ManageCampaigns $campaigns): JsonResponse
    {
        return response()->json($campaigns->update($campaign, $this->authenticatedUser($request)->id, $this->campaignInput($request, false)));
    }

    /** @return array<string, mixed> */
    private function campaignInput(Request $request, bool $create): array
    {
        $rules = [
            'fee_type' => 'sometimes|in:general,welfare,medical,funeral',
            'title' => ($create ? 'required' : 'sometimes|required').'|string|max:180',
            'description' => 'nullable|string|max:2000',
            'target_minor' => 'nullable|integer|min:1|max:10000000000',
            'fixed_amount_minor' => 'nullable|integer|min:1|max:100000000',
            'deadline' => 'nullable|date',
            'allow_anonymous' => 'sometimes|boolean',
        ];
        if ($create) {
            $rules['organization_id'] = 'required|integer|min:1';
            $rules['currency'] = 'sometimes|in:TZS';
        } else {
            foreach (['organization_id', 'currency', 'status'] as $immutable) {
                $rules[$immutable] = 'missing';
            }
        }
        $data = $request->validate($rules);
        if (isset($data['deadline'])) {
            $data['deadline'] = Carbon::parse((string) $data['deadline'], 'Africa/Dar_es_Salaam')->utc();
        }

        return $data;
    }

    public function publishCampaign(Request $request, Campaign $campaign, ManageCampaigns $campaigns): JsonResponse
    {
        return response()->json($campaigns->submit($campaign, $this->authenticatedUser($request)->id));
    }

    public function reviewCampaign(Request $request, Campaign $campaign, ManageCampaigns $campaigns): JsonResponse
    {
        $reviewer = $this->authenticatedUser($request);
        abort_unless($reviewer->hasVerifiedEmail(), 403);
        $data = $request->validate(['decision' => 'required|in:approved,rejected', 'reason' => 'required_if:decision,rejected|nullable|string|max:500']);

        return response()->json($campaigns->decide($campaign, $reviewer->id, (string) $data['decision'], isset($data['reason']) ? (string) $data['reason'] : null));
    }

    public function closeCampaign(Campaign $campaign, ManageCampaigns $campaigns): JsonResponse
    {
        abort_unless(Auth::check(), 401);

        return response()->json($campaigns->close($campaign, (int) Auth::id()));
    }

    public function wallet(CheckoutFees $fees): InertiaResponse
    {
        $user = $this->authenticatedUser(request());
        $tickets = Ticket::query()->where('tickets.user_id', $user->id)
            ->join('events', 'events.id', '=', 'tickets.event_id')
            ->leftJoin('event_seats', 'event_seats.ticket_id', '=', 'tickets.id')->leftJoin('seats', 'seats.id', '=', 'event_seats.seat_id')
            ->select('tickets.public_id', 'tickets.status', 'tickets.event_id', 'events.title', 'events.venue', 'events.starts_at', 'events.status as event_status', 'events.attendance_certificates', 'seats.label as seat_label')
            ->orderByDesc('tickets.id')->paginate(30);
        $holds = Reservation::query()->where('reservations.user_id', $user->id)->where('reservations.status', 'held')
            ->where('reservations.expires_at', '>', now())
            ->join('events', 'events.id', '=', 'reservations.event_id')
            ->join('ticket_categories', 'ticket_categories.id', '=', 'reservations.ticket_category_id')
            ->select('reservations.id', 'reservations.event_id', 'reservations.hold_key', 'reservations.quantity', 'reservations.expires_at',
                'reservations.ticket_category_id', 'reservations.organization_id', 'events.title', 'events.fee_type', 'ticket_categories.name',
                'ticket_categories.price_minor', 'ticket_categories.currency')
            ->orderByDesc('reservations.id')->limit(30)->get();
        $seatHolds = DB::table('seat_holds as sh')
            ->join('event_seats as es', fn ($join) => $join->on('es.id', '=', 'sh.event_seat_id')->on('es.event_id', '=', 'sh.event_id'))
            ->join('seats as s', 's.id', '=', 'es.seat_id')
            ->where(['sh.user_id' => $user->id, 'sh.status' => 'held'])->where('sh.expires_at', '>', now())
            ->whereIn('sh.reservation_id', $holds->modelKeys())->orderBy('s.row_code')->orderBy('s.row_position')->orderBy('es.id')
            ->get(['sh.reservation_id', 'sh.hold_key', 'sh.event_id', 's.label'])->groupBy('reservation_id');
        $fees->decorate($holds, 'ticket');
        foreach ($holds as $hold) {
            $seats = $seatHolds->get($hold->id)?->where('event_id', $hold->event_id);
            $single = $hold->quantity === 1 ? $seats?->first() : null;
            $hold->setAttribute('seat_hold_key', $single->hold_key ?? null);
            $hold->setAttribute('seat_label', $single->label ?? null);
            $hold->setAttribute('seat_labels', $seats?->pluck('label')->values()->all() ?? []);
            $hold->setAttribute('quote', $fees->quote((int) $hold->getAttribute('price_minor') * (int) $hold->quantity, $hold->getAttribute('checkout_fee')));
        }

        $payables = DB::table('payment_intents as p')
            ->leftJoin('orders as o', fn ($join) => $join->on('o.id', '=', 'p.order_id')->on('o.organization_id', '=', 'p.organization_id'))
            ->leftJoin('contributions as c', fn ($join) => $join->on('c.id', '=', 'p.contribution_id')->on('c.organization_id', '=', 'p.organization_id'))
            ->leftJoin('events as e', fn ($join) => $join->on('e.id', '=', 'o.event_id')->on('e.organization_id', '=', 'o.organization_id'))
            ->leftJoin('campaigns as campaign', fn ($join) => $join->on('campaign.id', '=', 'c.campaign_id')->on('campaign.organization_id', '=', 'c.organization_id'))
            ->where(fn ($q) => $q->where('o.user_id', $user->id)->orWhere('c.user_id', $user->id))
            ->where('p.provider', 'sandbox')->whereIn('p.status', ['confirmed', 'refunded'])->where('p.amount_minor', '>', 0)
            ->orderByDesc('p.id')->limit(20)->select('p.id', 'p.amount_minor', 'p.currency', 'p.order_id')
            ->selectSub(DB::table('refunds as r')->select('r.status')->whereColumn('r.payment_intent_id', 'p.id')
                ->whereColumn('r.organization_id', 'p.organization_id')->latest('r.id')->limit(1), 'refund_status')
            ->selectRaw("p.amount_minor - COALESCE((SELECT SUM(r.amount_minor) FROM refunds r WHERE r.payment_intent_id = p.id AND r.organization_id = p.organization_id AND r.status = 'completed'), 0) AS refundable_minor")
            ->selectRaw('CASE WHEN c.id IS NOT NULL THEN 1 ELSE 0 END AS allows_partial')
            ->selectRaw('COALESCE(e.title, campaign.title) as title')
            ->get();

        $orders = $payables->pluck('order_id')->filter();
        $eligible = DB::table('order_items')->whereIn('order_id', $orders)
            ->groupBy('order_id')->havingRaw('COUNT(*) = 1 AND MAX(quantity) BETWEEN 2 AND 50')->pluck('order_id');
        $options = DB::table('tickets as t')->leftJoin('event_seats as es', function ($join) {
            $join->on('es.ticket_id', '=', 't.id')->on('es.event_id', '=', 't.event_id');
        })->leftJoin('seats as s', 's.id', '=', 'es.seat_id')->whereIn('t.order_id', $eligible)
            ->where('t.user_id', $user->id)->where('t.status', 'valid')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('ticket_transfers as x')->join('tickets as moved', 'moved.id', '=', 'x.ticket_id')
                ->where('x.status', 'accepted')->whereColumn('moved.order_id', 't.order_id')->whereColumn('x.organization_id', 't.organization_id'))
            ->orderBy('t.id')->get(['t.order_id', 't.public_id', 's.label as seat_label'])->groupBy('order_id');
        foreach ($payables as $payable) {
            $payable->ticket_options = ($options->get($payable->order_id) ?? collect())->map(fn ($ticket) => [
                'public_id' => $ticket->public_id, 'seat_label' => $ticket->seat_label,
            ])->all();
            unset($payable->order_id);
        }

        $checkoutStatuses = DB::table('orders as o')->join('events as e', 'e.id', '=', 'o.event_id')
            ->where('o.user_id', $user->id)->whereNotNull('o.expires_at')
            ->whereIn('o.status', ['pending', 'expired', 'failed', 'review_required', 'compensated'])
            ->orderByDesc('o.id')->limit(20)->get(['o.public_id', 'o.status', 'o.expires_at', 'e.title']);

        return Inertia::render('Wallet', ['user' => $user->only('name'), 'tickets' => $tickets, 'holds' => $holds, 'payments' => $payables, 'checkoutStatuses' => $checkoutStatuses]);
    }

    public function ticketCode(string $publicId, WalletCredential $credentials): JsonResponse
    {
        [, $code] = $credentials->forOwner($this->authenticatedUser(request())->id, $publicId);

        return response()->json(['code' => $code])->header('Cache-Control', 'private, no-store');
    }

    public function dashboard(CheckoutFees $fees, OrganizationBranding $branding): Response
    {
        abort_unless(Auth::check(), 401);
        $user = $this->authenticatedUser(request());

        $memberships = DB::table('memberships')->join('organizations', 'organizations.id', '=', 'memberships.organization_id')
            ->where('memberships.user_id', $user->id)->where('memberships.status', 'active')->where('organizations.status', 'active')
            ->orderBy('organizations.name')->get(['memberships.id', 'organization_id', 'memberships.status', 'organizations.name', 'organizations.type'])
            ->map(fn ($row) => ['id' => $row->id, 'status' => $row->status, 'organization' => ['id' => $row->organization_id, 'name' => $row->name, 'type' => $row->type]]);

        $response = Inertia::render('Dashboard', [
            'user' => $user->only(['id', 'name', 'email', 'email_verified_at']),
            'orders' => $user->orders()->with(['items', 'tickets', 'payment:id,order_id,status,provider'])->latest()->limit(20)->get(),
            'memberships' => $memberships,
            'memberEvents' => $branding->decorate($fees->decorate(Event::query()->whereIn('organization_id', $memberships->pluck('organization.id'))
                ->where('visibility', 'restricted')->withExists('eventSeats as assigned_seating')->where('ends_at', '>', now())
                ->whereIn('status', ['published', 'registration_open', 'ongoing'])->with(['ticketCategories' => fn ($q) => $q->where('active', true)])
                ->orderBy('starts_at')->limit(20)->get(), 'ticket')),
            'institutions' => Organization::query()->where('status', 'active')->whereIn('type', ['university', 'college'])->orderBy('name')->limit(100)->get(['id', 'name']),
            'verifications' => $user->studentVerifications()->latest()->limit(5)->get(['id', 'institution', 'status', 'created_at']),
            'notifications' => UserNotification::query()->where('user_id', $user->id)->latest()->limit(10)->get()->map(NoticeText::forDisplay(...)),
        ])->toResponse(request());
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
