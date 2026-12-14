<?php
namespace App\Http\Controllers;

use App\Domain\Checkin\ScanTicket;
use App\Domain\Contributions\MakeContribution;
use App\Domain\Contributions\ManageCampaigns;
use App\Domain\Events\ManageEvents;
use App\Domain\Expenses\ApproveExpense;
use App\Domain\Expenses\RequestExpense;
use App\Domain\Handover\TransferLeadership;
use App\Domain\Notifications\NotifyUser;
use App\Domain\Seating\HoldSeat;
use App\Domain\Payments\RefundPayment;
use App\Domain\Ticketing\HoldTickets;
use App\Domain\Ticketing\PurchaseTicket;
use App\Models\Campaign;
use App\Models\Event;
use App\Models\PaymentIntent;
use App\Models\TicketCategory;
use App\Models\UserNotification;
use App\Models\StudentVerification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Domain\Organizations\TenantContext;
use Inertia\Inertia;

class PlatformController extends Controller
{
    public function loginPage() { return Inertia::render('Login'); }
    public function registerPage() { return Inertia::render('Register'); }

    public function home()
    {
        return Inertia::render('Welcome', [
            'tagline' => __('messages.tagline'),
            'events' => Event::query()->whereIn('status',['published','registration_open','ongoing'])->where('visibility','public')->with('ticketCategories')->orderBy('starts_at')->limit(12)->get(),
            'campaigns' => Campaign::query()->where('status','published')->withSum(['contributions as raised_minor' => fn($q) => $q->where('status','confirmed')], 'amount_minor')->latest()->limit(12)->get(),
        ]);
    }

    public function events()
    {
        return response()->json(Event::query()->whereIn('status',['published','registration_open','ongoing'])->where('visibility','public')->with('ticketCategories')->orderBy('starts_at')->paginate(20));
    }

    public function campaigns()
    {
        return response()->json(Campaign::query()->where('status','published')->withSum(['contributions as raised_minor' => fn($q) => $q->where('status','confirmed')], 'amount_minor')->latest()->paginate(20));
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email'=>'required|email','password'=>'required|string']);
        if (!Auth::attempt($data, $request->boolean('remember'))) return back()->withErrors(['email'=>'Invalid credentials.']);
        $request->session()->regenerate();
        return redirect()->intended('/dashboard');
    }

    public function register(Request $request)
    {
        $data = $request->validate(['name'=>'required|string|max:120','email'=>'required|email|max:255|unique:users,email','password'=>'required|string|min:12|confirmed']);
        $user = User::create($data);
        Auth::login($user);
        $request->session()->regenerate();
        return redirect('/dashboard');
    }

    public function logout(Request $request)
    {
        Auth::logout(); $request->session()->invalidate(); $request->session()->regenerateToken(); return redirect('/');
    }

    public function submitStudentVerification(Request $request)
    {
        $data = $request->validate([
            'institution' => 'required|string|max:160',
            'student_number' => 'required|string|max:120',
        ]);

        $verification = StudentVerification::create([
            ...$data,
            'user_id' => Auth::id(),
            'status' => 'pending',
        ]);

        return response()->json($verification, 201);
    }

    public function studentVerificationStatus()
    {
        return response()->json(Auth::user()->studentVerifications()->latest()->get());
    }

    public function reviewStudentVerification(Request $request, StudentVerification $verification)
    {
        abort_unless(Auth::user()->hasAnyRole(['admin', 'super-admin']), 403);
        $data = $request->validate([
            'status' => 'required|in:approved,rejected',
            'review_note' => 'nullable|string|max:1000',
        ]);

        $verification->update([
            ...$data,
            'reviewed_by' => Auth::id(),
            'reviewed_at' => now(),
        ]);

        return response()->json($verification->fresh());
    }

    public function purchase(Request $request, TicketCategory $category, PurchaseTicket $purchase)
    {
        abort_unless(Auth::check(), 401);
        $category->loadMissing('event');
        abort_unless($category->event && DB::table('memberships')->where('organization_id', $category->event->organization_id)->where('user_id', Auth::id())->where('status', 'active')->exists(), 403);
        $data = $request->validate(['quantity'=>'required|integer|min:1|max:50']);
        $key = $request->header('Idempotency-Key') ?: $request->input('idempotency_key');
        abort_if(!$key || strlen($key) > 120, 422, 'Idempotency-Key is required.');
        return response()->json($purchase->execute((int) Auth::id(), $category, (int) $data['quantity'], $key), 201);
    }

    public function reserve(Request $request, TicketCategory $category, HoldTickets $hold)
    {
        abort_unless(Auth::check(), 401);
        $category->loadMissing('event');
        abort_unless($category->event && DB::table('memberships')->where('organization_id', $category->event->organization_id)->where('user_id', Auth::id())->where('status', 'active')->exists(), 403);
        $data = $request->validate(['quantity'=>'required|integer|min:1|max:50']);
        return response()->json($hold->execute((int) Auth::id(), $category, (int) $data['quantity']), 201);
    }

    public function scan(Request $request, Event $event, ScanTicket $scanner)
    {
        abort_unless(Auth::check(), 401);
        $context = app(\App\Domain\Organizations\TenantContext::class);
        $context->activate((int) $event->organization_id);
        try {
            abort_unless(app(\App\Domain\Organizations\OrganizationAuthorization::class)->allows((int) Auth::id(), 'tickets.scan'), 403);
        } finally {
            $context->clear();
        }
        $data = $request->validate(['public_id'=>'required|string','token'=>'nullable|string|max:300','gate'=>'nullable|string|max:80']);
        return response()->json(['result'=>$scanner->execute($event->organization_id, $event->id, $data['public_id'], Auth::id(), $data['gate'] ?? null, $data['token'] ?? null)]);
    }

    public function contribute(Request $request, Campaign $campaign, MakeContribution $contribute)
    {
        $data = $request->validate(['amount_minor'=>'required|integer|min:1','anonymous'=>'sometimes|boolean']);
        $key = $request->header('Idempotency-Key') ?: $request->input('idempotency_key');
        abort_if(!$key || strlen($key) > 120, 422, 'Idempotency-Key is required.');
        return response()->json($contribute->execute($campaign, Auth::id(), (int) $data['amount_minor'], (bool) ($data['anonymous'] ?? false), $key), 201);
    }

    public function refund(Request $request, PaymentIntent $payment, RefundPayment $refund)
    {
        abort_unless(Auth::check(), 401);
        $ownsOrder = $payment->order_id && DB::table('orders')->where('id', $payment->order_id)->where('user_id', Auth::id())->exists();
        $ownsContribution = $payment->contribution_id && DB::table('contributions')->where('id', $payment->contribution_id)->where('user_id', Auth::id())->exists();
        abort_unless($ownsOrder || $ownsContribution, 403);
        $data = $request->validate(['amount_minor'=>'required|integer|min:1']);
        return response()->json($refund->execute((int) Auth::id(), $payment, (int) $data['amount_minor']), 201);
    }

    public function requestExpense(Request $request, RequestExpense $requestExpense)
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['organization_id'=>'required|integer|min:1','description'=>'required|string|max:500','amount_minor'=>'required|integer|min:1','currency'=>'sometimes|string|size:3']);
        return response()->json($requestExpense->execute((int) $data['organization_id'], (int) Auth::id(), $data['description'], (int) $data['amount_minor'], $data['currency'] ?? 'TZS'), 201);
    }

    public function approveExpense(Request $request, int $expense, ApproveExpense $approveExpense)
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['decision'=>'required|in:approved,rejected','note'=>'nullable|string|max:1000']);
        return response()->json($approveExpense->execute($expense, (int) Auth::id(), $data['decision'], $data['note'] ?? null));
    }

    public function createHandover(Request $request, TransferLeadership $transfer)
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['organization_id'=>'required|integer|min:1','to_user_id'=>'required|integer|min:1','payload'=>'sometimes|array']);
        return response()->json($transfer->create((int) $data['organization_id'], (int) Auth::id(), (int) $data['to_user_id'], $data['payload'] ?? []), 201);
    }

    public function acceptHandover(int $handover, TransferLeadership $transfer)
    {
        abort_unless(Auth::check(), 401);
        return response()->json($transfer->accept($handover, (int) Auth::id()));
    }

    public function notifications()
    {
        abort_unless(Auth::check(), 401);
        return response()->json(UserNotification::query()->where('user_id', Auth::id())->latest()->paginate(30));
    }

    public function readNotification(string $notification, NotifyUser $notify)
    {
        abort_unless(Auth::check(), 401);
        $notify->markRead((int) Auth::id(), $notification);
        return response()->noContent();
    }

    public function notificationPreference(Request $request, NotifyUser $notify)
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['channel'=>'required|in:in_app,email,sms,push','enabled'=>'required|boolean']);
        $notify->setPreference((int) Auth::id(), $data['channel'], (bool) $data['enabled']);
        return response()->json(['channel'=>$data['channel'],'enabled'=>(bool) $data['enabled']]);
    }

    public function holdSeat(Request $request, int $event, HoldSeat $holdSeat)
    {
        abort_unless(Auth::check(), 401);
        abort_unless(DB::table('memberships')->where('organization_id', DB::table('events')->where('id',$event)->value('organization_id'))->where('user_id', Auth::id())->where('status','active')->exists(), 403);
        $data = $request->validate(['seat_id'=>'required|integer|min:1']);
        return response()->json($holdSeat->execute($event, (int) $data['seat_id'], (int) Auth::id()), 201);
    }

    public function createEvent(Request $request, ManageEvents $events)
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['organization_id'=>'required|integer|min:1','title'=>'required|string|max:180','slug'=>'required|string|max:180','description'=>'nullable|string','venue'=>'nullable|string|max:180','starts_at'=>'required|date','ends_at'=>'required|date|after:starts_at','visibility'=>'sometimes|in:public,private,restricted','capacity'=>'nullable|integer|min:1','currency'=>'sometimes|string|size:3']);
        return response()->json($events->create((int) $data['organization_id'], (int) Auth::id(), $data), 201);
    }

    public function updateEvent(Request $request, Event $event, ManageEvents $events)
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['title'=>'sometimes|string|max:180','description'=>'nullable|string','venue'=>'nullable|string|max:180','starts_at'=>'sometimes|date','ends_at'=>'sometimes|date','visibility'=>'sometimes|in:public,private,restricted','capacity'=>'nullable|integer|min:1']);
        return response()->json($events->update($event, (int) Auth::id(), $data));
    }

    public function publishEvent(Event $event, ManageEvents $events)
    {
        abort_unless(Auth::check(), 401);
        return response()->json($events->publish($event, (int) Auth::id()));
    }

    public function createCampaign(Request $request, ManageCampaigns $campaigns)
    {
        abort_unless(Auth::check(), 401);
        $data = $request->validate(['organization_id'=>'required|integer|min:1','title'=>'required|string|max:180','description'=>'nullable|string','target_minor'=>'nullable|integer|min:1','fixed_amount_minor'=>'nullable|integer|min:1','deadline'=>'nullable|date','allow_anonymous'=>'sometimes|boolean','currency'=>'sometimes|string|size:3']);
        return response()->json($campaigns->create((int) $data['organization_id'], (int) Auth::id(), $data), 201);
    }

    public function publishCampaign(Campaign $campaign, ManageCampaigns $campaigns)
    {
        abort_unless(Auth::check(), 401);
        return response()->json($campaigns->publish($campaign, (int) Auth::id()));
    }

    public function closeCampaign(Campaign $campaign, ManageCampaigns $campaigns)
    {
        abort_unless(Auth::check(), 401);
        return response()->json($campaigns->close($campaign, (int) Auth::id()));
    }

    public function dashboard()
    {
        abort_unless(Auth::check(), 401);
        $user = Auth::user();

        // Activate tenant context from the user's active membership before querying
        // tenant-scoped models (e.g. Membership uses the BelongsToOrganization scope).
        $membership = DB::table('memberships')
            ->join('organizations', 'organizations.id', '=', 'memberships.organization_id')
            ->where('memberships.user_id', $user->id)
            ->where('memberships.status', 'active')
            ->where('organizations.status', 'active')
            ->first();
        abort_unless($membership, 403, 'No active organization membership.');

        app(TenantContext::class)->activate((int) $membership->organization_id);

        return Inertia::render('Dashboard', ['user'=>$user->only(['id','name','email']), 'orders'=>$user->orders()->with(['items','tickets'])->latest()->limit(20)->get(), 'memberships'=>$user->memberships()->with('organization')->where('status','active')->get()]);
    }
}
