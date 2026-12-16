<?php

namespace App\Http\Controllers;

use App\Domain\Checkin\ScanTicket;
use App\Domain\Organizations\OrganizationAuthorization;
use App\Models\Event;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

final class OfflineCheckinController extends Controller
{
    public function manifest(Request $request, Event $event, OrganizationAuthorization $authorization): JsonResponse
    {
        $this->authorizeScanner($request, $event, $authorization);
        abort_unless(in_array($event->status, ['published', 'registration_open', 'ongoing'], true), 409, __('Event is closed.'));
        $fingerprints = $event->tickets()->where('organization_id', $event->organization_id)->where('status', 'valid')
            ->orderBy('id')->limit(10001)->pluck('secret_hash')->all();
        abort_if(count($fingerprints) > 10000, 409, __('This event is too large for offline mode.'));
        $expires = now()->addMinutes(30)->getTimestamp();
        $reconcileUntil = now()->addHours(8)->getTimestamp();

        return response()->json([
            'fingerprints' => $fingerprints, 'expires' => $expires, 'reconcile_until' => $reconcileUntil,
            'grant' => Crypt::encryptString(json_encode([
                'actor' => (int) $this->authenticatedUser($request)->id, 'event' => (int) $event->id, 'tenant' => (int) $event->organization_id,
                'session' => hash('sha256', $request->session()->getId()), 'scan_until' => $expires, 'issued_at' => now()->getTimestamp(),
                'reconcile_until' => $reconcileUntil,
            ], JSON_THROW_ON_ERROR)),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function synchronize(Request $request, Event $event, OrganizationAuthorization $authorization, ScanTicket $scanner): JsonResponse
    {
        $this->authorizeScanner($request, $event, $authorization);
        $data = $request->validate([
            'grant' => 'required|string|max:2000',
            'scans' => 'required|array|min:1|max:25',
            'scans.*.id' => 'required|uuid|distinct',
            'scans.*.public_id' => 'required|string|max:100',
            'scans.*.token' => 'required|string|max:300',
            'scans.*.gate' => 'nullable|string|max:80',
            'scans.*.scanned_unix' => 'required|integer|min:1',
        ]);
        try {
            $grant = json_decode(Crypt::decryptString($data['grant']), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            abort(403, __('Invalid offline grant.'));
        }
        abort_unless(is_array($grant) && $grant['actor'] === (int) $this->authenticatedUser($request)->id
            && $grant['event'] === (int) $event->id && $grant['tenant'] === (int) $event->organization_id
            && hash_equals($grant['session'], hash('sha256', $request->session()->getId()))
            && $grant['reconcile_until'] >= now()->getTimestamp(), 403, __('Offline grant expired or does not match this session.'));
        $receipts = [];
        foreach ($data['scans'] as $scan) {
            $result = $scan['scanned_unix'] >= $grant['issued_at'] && $scan['scanned_unix'] <= min(now()->getTimestamp(), $grant['scan_until'])
                ? $scanner->execute($event->organization_id, $event->id, $scan['public_id'], $this->authenticatedUser($request)->id, $scan['gate'] ?? null, $scan['token'], $scan['id'])
                : 'offline_window_expired';
            $receipts[] = ['id' => $scan['id'], 'result' => $result];
        }

        return response()->json(['receipts' => $receipts])->header('Cache-Control', 'private, no-store');
    }

    private function authorizeScanner(Request $request, Event $event, OrganizationAuthorization $authorization): void
    {
        abort_unless($authorization->forOrganization((int) $event->organization_id, (int) $this->authenticatedUser($request)->id, 'tickets.scan'), 403);
    }
}
