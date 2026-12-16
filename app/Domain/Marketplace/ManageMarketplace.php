<?php

namespace App\Domain\Marketplace;

use App\Domain\Audit\AuditRecorder;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ManageMarketplace
{
    public function __construct(private readonly MarketAccess $access, private readonly AuditRecorder $audit) {}

    public function applyVendor(Organization $org, User $user, string $name): int
    {
        abort_unless($this->access->canBrowse($org, $user), 403);

        return DB::transaction(function () use ($org, $user, $name) {
            DB::table('memberships')->where(['organization_id' => $org->id, 'user_id' => $user->id])->lockForUpdate()->first();
            abort_unless($this->access->canBrowse($org, $user), 403);
            $prior = DB::table('market_vendors')->where(['organization_id' => $org->id, 'user_id' => $user->id])->value('id');
            abort_if($prior, 409, __('You already have an application in this organization.'));
            $id = DB::table('market_vendors')->insertGetId([
                'organization_id' => $org->id, 'user_id' => $user->id, 'name' => $name,
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('market.vendor.applied', 'market_vendor', $id, null, null, (int) $org->id);

            return $id;
        });
    }

    /** @param array<string, mixed> $values */
    public function submitOffer(Organization $org, User $user, array $values): int
    {
        abort_unless($this->access->canBrowse($org, $user), 403);
        if (isset($values['event_id'])) {
            abort_unless(DB::table('events')->where('organization_id', $org->id)->where('id', $values['event_id'])
                ->whereIn('visibility', ['public', 'restricted'])->whereIn('status', ['published', 'registration_open', 'ongoing'])
                ->where('ends_at', '>', now())->exists(), 422, __('Select an upcoming event in this organization.'));
        }
        $vendor = DB::table('market_vendors')->where([
            'organization_id' => $org->id, 'user_id' => $user->id, 'status' => 'approved',
        ])->value('id');
        abort_unless($vendor, 403, __('Vendor approval is required.'));
        $id = DB::table('market_offers')->insertGetId([
            ...$values, 'organization_id' => $org->id, 'vendor_id' => $vendor, 'currency' => 'TZS',
            'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->audit->record('market.offer.submitted', 'market_offer', $id, null, null, (int) $org->id);

        return $id;
    }

    public function moderate(Organization $org, User $user, string $target, int $id, bool $approve): void
    {
        abort_unless($this->access->canModerate($org, $user), 403);

        DB::transaction(function () use ($org, $user, $target, $id, $approve) {
            $table = $target === 'vendor' ? 'market_vendors' : 'market_offers';
            $entry = DB::table($table)->where('organization_id', $org->id)->where('id', $id)->lockForUpdate()->first();
            abort_unless($entry !== null, 404);
            $owner = $target === 'vendor' ? $entry->user_id : DB::table('market_vendors')
                ->where('organization_id', $org->id)->where('id', $entry->vendor_id)->value('user_id');
            abort_if((int) $owner === (int) $user->id, 403, __('Another moderator must review your request.'));
            $next = $approve ? 'approved' : 'rejected';
            if ($entry->status === $next) {
                return;
            }
            abort_unless($entry->status === 'pending', 409, __('This request has already been decided.'));
            DB::table($table)->where('organization_id', $org->id)->where('id', $id)->update(['status' => $next, 'updated_at' => now()]);
            $this->audit->record('market.'.$target.'.'.$next, 'market_'.$target, $id, ['status' => 'pending'], ['status' => $next], (int) $org->id);
        }, 3);
    }

    public function reserve(Organization $org, User $user, int $offerId, int $quantity, string $requestKey): \stdClass
    {
        abort_unless($this->access->canBrowse($org, $user), 403);

        return DB::transaction(function () use ($org, $user, $offerId, $quantity, $requestKey) {
            $offer = DB::table('market_offers as p')->join('market_vendors as v', fn ($join) => $join->on('v.id', '=', 'p.vendor_id')->on('v.organization_id', '=', 'p.organization_id'))
                ->where('p.organization_id', $org->id)->where('p.id', $offerId)->select('p.*', 'v.user_id as owner', 'v.status as vendor_status')->lockForUpdate()->first();
            abort_unless($offer !== null, 404);
            $key = hash('sha256', $org->id.':'.$user->id.':'.$offerId.':'.$requestKey);
            $existing = DB::table('market_reservations')->where(['organization_id' => $org->id, 'offer_id' => $offerId, 'request_key' => $key])->first();
            if ($existing) {
                abort_unless((int) $existing->quantity === $quantity, 409, __('This reservation key was used with a different quantity.'));

                return $existing;
            }
            abort_if((int) $offer->owner === (int) $user->id, 403, __('You cannot reserve your own listing.'));
            $expires = now()->addDay();
            if ($offer->event_id !== null) {
                $end = DB::table('events')->where(['organization_id' => $org->id, 'id' => $offer->event_id])
                    ->where('ends_at', '>', now())->whereIn('visibility', ['public', 'restricted'])
                    ->whereIn('status', ['published', 'registration_open', 'ongoing'])->value('ends_at');
                abort_unless($end, 409, __('This event is no longer taking add-on reservations.'));
                $eventEnd = Carbon::parse($end);
                if ($eventEnd->lt($expires)) {
                    $expires = $eventEnd;
                }
            }
            abort_unless($offer->status === 'approved' && $offer->vendor_status === 'approved', 409, __('This listing is unavailable.'));
            $encumbered = (int) DB::table('market_reservations')->where(['organization_id' => $org->id, 'offer_id' => $offerId])
                ->where(fn ($q) => $q->whereIn('status', ['paid', 'fulfilled'])->orWhere(fn ($hold) => $hold->where('status', 'held')->where('expires_at', '>', now())))
                ->sum('quantity');
            abort_if($quantity + $encumbered > $offer->stock, 409, __('There is not enough stock.'));
            $id = DB::table('market_reservations')->insertGetId([
                'organization_id' => $org->id, 'offer_id' => $offerId, 'user_id' => $user->id,
                'public_code' => (string) Str::ulid(), 'request_key' => $key, 'quantity' => $quantity,
                'quoted_unit_price' => $offer->unit_price, 'currency' => $offer->currency,
                'status' => 'held', 'sandbox_checkout_required' => PayMarketReservation::enabled() && (int) $offer->unit_price > 0, 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record('market.reserved', 'market_reservation', $id, null, null, (int) $org->id);

            return DB::table('market_reservations')->where('id', $id)->firstOrFail();
        }, 3);
    }

    public function transition(Organization $org, User $user, string $code, bool $fulfill): void
    {
        // A participant can still release an existing reservation if plan access was removed.
        abort_if($fulfill && ! $this->access->canBrowse($org, $user), 403);
        DB::transaction(function () use ($org, $user, $code, $fulfill) {
            $reservation = DB::table('market_reservations')->where(['organization_id' => $org->id, 'public_code' => $code])->first();
            abort_unless($reservation !== null, 404);
            $offer = DB::table('market_offers as p')->join('market_vendors as v', fn ($join) => $join->on('v.id', '=', 'p.vendor_id')->on('v.organization_id', '=', 'p.organization_id'))
                ->where('p.organization_id', $org->id)->where('p.id', $reservation->offer_id)->select('v.user_id', 'v.status')->lockForUpdate()->first();
            $reservation = DB::table('market_reservations')->where(['organization_id' => $org->id, 'id' => $reservation->id])->lockForUpdate()->firstOrFail();
            abort_unless($fulfill ? ($offer && $offer->status === 'approved' && (int) $offer->user_id === (int) $user->id) : (int) $reservation->user_id === (int) $user->id, 403);
            $next = $fulfill ? 'fulfilled' : 'cancelled';
            if ($reservation->status === $next) {
                return;
            }
            if ($fulfill) {
                $pendingRefund = DB::table('market_refunds as r')
                    ->join('market_payments as p', fn ($join) => $join->on('p.id', '=', 'r.payment_id')->on('p.organization_id', '=', 'r.organization_id'))
                    ->where(['p.organization_id' => $org->id, 'p.reservation_id' => $reservation->id, 'r.status' => 'requested'])
                    ->lockForUpdate()->first(['r.id']);
                abort_if($pendingRefund !== null, 409, __('A finance decision is pending for this pickup.'));
                $needsPayment = (bool) $reservation->sandbox_checkout_required;
                abort_unless($reservation->status === 'paid' || (! $needsPayment && $reservation->status === 'held' && now()->lt($reservation->expires_at)),
                    409, __('This reservation is not paid or is no longer open.'));
            } else {
                abort_unless($reservation->status === 'held', 409, __('Paid or closed reservations cannot be cancelled here.'));
            }
            DB::table('market_reservations')->where(['organization_id' => $org->id, 'id' => $reservation->id])->update(['status' => $next, 'updated_at' => now()]);
            $this->audit->record('market.reservation.'.$next, 'market_reservation', $reservation->id, ['status' => $reservation->status], ['status' => $next], (int) $org->id);
        }, 3);
    }
}
