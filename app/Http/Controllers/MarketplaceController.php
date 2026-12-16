<?php

namespace App\Http\Controllers;

use App\Domain\Marketplace\ManageMarketplace;
use App\Domain\Marketplace\MarketAccess;
use App\Domain\Marketplace\PayMarketReservation;
use App\Domain\Marketplace\RefundMarketPayment;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class MarketplaceController extends Controller
{
    public function __construct(private readonly MarketAccess $access, private readonly ManageMarketplace $market) {}

    public function show(Request $request, Organization $organization, OrganizationAuthorization $roles): Response
    {
        $user = $this->authenticatedUser($request);
        $canBrowse = $this->access->canBrowse($organization, $user);
        $moderator = $this->access->canModerate($organization, $user);
        $org = $organization->id;
        $refundsEnabled = RefundMarketPayment::enabled();
        $canRefund = $refundsEnabled && $roles->forOrganization((int) $org, (int) $user->id, 'refunds.decide');
        $mine = DB::table('market_reservations as r')
            ->leftJoin('market_payments as m', fn ($join) => $join->on('m.reservation_id', '=', 'r.id')->on('m.organization_id', '=', 'r.organization_id'))
            ->leftJoin('market_refunds as f', fn ($join) => $join->on('f.payment_id', '=', 'm.id')->on('f.organization_id', '=', 'm.organization_id'))
            ->join('market_offers as p', fn ($join) => $join->on('p.id', '=', 'r.offer_id')->on('p.organization_id', '=', 'r.organization_id'))
            ->where('r.organization_id', $org)->where('r.user_id', $user->id)->orderByDesc('r.id')->limit(50)
            ->get(['p.name', 'r.public_code', 'r.quantity', 'r.quoted_unit_price', 'r.currency', 'r.status', 'r.expires_at', 'r.sandbox_checkout_required', 'f.status as refund_status']);
        abort_unless($canBrowse || $canRefund || $mine->isNotEmpty(), 403);
        $vendor = $canBrowse ? DB::table('market_vendors')->where(['organization_id' => $org, 'user_id' => $user->id])->first(['id', 'name', 'status']) : null;
        $offers = DB::table('market_offers as p')->join('market_vendors as v', fn ($join) => $join->on('v.id', '=', 'p.vendor_id')->on('v.organization_id', '=', 'p.organization_id'))
            ->leftJoin('events as e', fn ($join) => $join->on('e.id', '=', 'p.event_id')->on('e.organization_id', '=', 'p.organization_id'))
            ->where('p.organization_id', $org);
        $pickup = $vendor?->status === 'approved' ? DB::table('market_reservations as r')
            ->join('market_offers as p', fn ($join) => $join->on('p.id', '=', 'r.offer_id')->on('p.organization_id', '=', 'r.organization_id'))
            ->where('r.organization_id', $org)->where('p.vendor_id', $vendor->id)
            ->where(fn ($q) => $q->where('r.status', 'paid')->orWhere(fn ($held) => $held->where('r.status', 'held')
                ->where('r.expires_at', '>', now())->where('r.sandbox_checkout_required', false)))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('market_refunds as f')
                ->join('market_payments as m', fn ($join) => $join->on('m.id', '=', 'f.payment_id')->on('m.organization_id', '=', 'f.organization_id'))
                ->whereColumn('m.reservation_id', 'r.id')->whereColumn('m.organization_id', 'r.organization_id')->where('f.status', 'requested'))
            ->orderBy('r.expires_at')->limit(50)
            ->get(['p.name', 'r.public_code', 'r.quantity', 'r.quoted_unit_price', 'r.currency', 'r.expires_at']) : [];
        $catalog = $canBrowse ? (clone $offers)->where('p.status', 'approved')->where('v.status', 'approved')
            ->where(fn ($q) => $q->whereNull('p.event_id')->orWhere(fn ($q) => $q->whereIn('e.visibility', ['public', 'restricted'])
                ->whereIn('e.status', ['published', 'registration_open', 'ongoing'])->where('e.ends_at', '>', now())))
            ->orderByDesc('p.id')->paginate(25, ['p.id', 'p.name', 'p.description', 'p.currency', 'p.unit_price', 'v.name as vendor_name', 'e.title as event_title', 'v.user_id as vendor_user_id']) : null;

        $catalog?->through(function ($item) use ($user) {
            $item->own_listing = (int) $item->vendor_user_id === (int) $user->id;
            unset($item->vendor_user_id);

            return $item;
        });

        $response = Inertia::render('Marketplace', [
            'user' => $user->only(['id', 'name']),
            'organization' => $organization->only(['id', 'name']),
            'enabled' => $canBrowse,
            'canModerate' => $moderator,
            'sandboxCheckout' => $canBrowse && PayMarketReservation::enabled(),
            'vendor' => $vendor,
            'catalog' => $catalog,
            'mine' => $mine,
            'refundsEnabled' => $refundsEnabled,
            'refundQueue' => $canRefund ? DB::table('market_refunds as f')
                ->join('market_payments as m', fn ($join) => $join->on('m.id', '=', 'f.payment_id')->on('m.organization_id', '=', 'f.organization_id'))
                ->join('market_reservations as r', fn ($join) => $join->on('r.id', '=', 'm.reservation_id')->on('r.organization_id', '=', 'm.organization_id'))
                ->join('market_offers as p', fn ($join) => $join->on('p.id', '=', 'r.offer_id')->on('p.organization_id', '=', 'r.organization_id'))
                ->join('market_vendors as v', fn ($join) => $join->on('v.id', '=', 'p.vendor_id')->on('v.organization_id', '=', 'p.organization_id'))
                ->where(['f.organization_id' => $org, 'f.status' => 'requested'])->where('f.requested_by', '!=', $user->id)
                ->where('v.user_id', '!=', $user->id)->oldest('f.id')->limit(35)
                ->get(['f.id', 'p.name', 'm.currency', 'm.amount_minor']) : [],
            'pickup' => $pickup,
            'events' => $vendor?->status === 'approved' ? DB::table('events')->where('organization_id', $org)->where('ends_at', '>', now())
                ->whereIn('visibility', ['public', 'restricted'])->whereIn('status', ['published', 'registration_open', 'ongoing'])
                ->orderBy('starts_at')->limit(50)->get(['id', 'title']) : [],
            'pendingVendors' => $moderator ? DB::table('market_vendors')->where('organization_id', $org)->where('status', 'pending')
                ->where('user_id', '!=', $user->id)->oldest()->limit(50)->get(['id', 'name']) : [],
            'pendingOffers' => $moderator ? (clone $offers)->where('p.status', 'pending')->where('v.user_id', '!=', $user->id)
                ->orderBy('p.id')->limit(50)->get(['p.id', 'p.name', 'p.description', 'p.unit_price', 'p.currency', 'v.name as vendor_name']) : [],
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function apply(Request $request, Organization $organization): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:120']);

        return response()->json(['id' => $this->market->applyVendor($organization, $this->authenticatedUser($request), $data['name'])], 201);
    }

    public function submit(Request $request, Organization $organization): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:120', 'description' => 'required|string|max:700',
            'unit_price' => 'required|integer|min:0|max:10000000', 'stock' => 'required|integer|min:1|max:10000',
            'event_id' => 'nullable|integer|min:1',
        ]);

        return response()->json(['id' => $this->market->submitOffer($organization, $this->authenticatedUser($request), $data)], 201);
    }

    public function moderate(Request $request, Organization $organization, string $target, int $id): Response
    {
        $data = $request->validate(['decision' => 'required|in:approved,rejected']);
        $this->market->moderate($organization, $this->authenticatedUser($request), $target, $id, $data['decision'] === 'approved');

        return response()->noContent();
    }

    public function reserve(Request $request, Organization $organization, int $offer): JsonResponse
    {
        $data = $request->validate(['quantity' => 'required|integer|min:1|max:10']);
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[a-zA-Z0-9_-]{12,100}$/D', $key), 422, __('Idempotency-Key is required.'));
        $result = $this->market->reserve($organization, $this->authenticatedUser($request), $offer, (int) $data['quantity'], $key);

        return response()->json([
            'code' => $result->public_code, 'quantity' => $result->quantity,
            'currency' => $result->currency, 'unit_price' => $result->quoted_unit_price,
            'status' => $result->status, 'expires_at' => $result->expires_at,
        ], 201);
    }

    public function checkout(Request $request, Organization $organization, string $code, PayMarketReservation $pay): JsonResponse
    {
        $data = $request->validate(['expected_total_minor' => 'required|integer|min:1|max:100000000']);
        $key = $request->header('Idempotency-Key');
        abort_unless(is_string($key) && preg_match('/^[a-zA-Z0-9_-]{12,100}$/D', $key), 422, __('Idempotency-Key is required.'));

        return response()->json($pay->execute($organization, $this->authenticatedUser($request), $code, (int) $data['expected_total_minor'], $key));
    }

    public function requestRefund(Request $request, Organization $organization, string $code, RefundMarketPayment $refund): JsonResponse
    {
        return response()->json($refund->request($organization, $this->authenticatedUser($request), $code), 201);
    }

    public function decideRefund(Request $request, Organization $organization, int $id, RefundMarketPayment $refund): JsonResponse
    {
        $values = $request->validate(['decision' => 'required|in:approved,rejected']);

        return response()->json($refund->decide($organization, $this->authenticatedUser($request), $id, $values['decision'] === 'approved'));
    }

    public function updateReservation(Request $request, Organization $organization, string $code): Response
    {
        $data = $request->validate(['action' => 'required|in:fulfill,cancel']);
        $this->market->transition($organization, $this->authenticatedUser($request), $code, $data['action'] === 'fulfill');

        return response()->noContent();
    }
}
