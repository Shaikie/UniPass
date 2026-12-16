<?php

namespace App\Http\Controllers;

use App\Domain\Attendance\ManageCertificates;
use App\Models\Event;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class CertificatesController extends Controller
{
    public function close(Request $request, Event $event, ManageCertificates $service): JsonResponse
    {
        $fields = $request->validate(['certificates' => 'required|boolean']);

        return response()->json($service->closeEvent($event, (int) $this->authenticatedUser($request)->id, $fields['certificates']));
    }

    public function issue(Request $request, Event $event, ManageCertificates $service): RedirectResponse
    {
        $certificate = $service->issue($event, $this->authenticatedUser($request));

        return redirect()->route('certificate.print', ['code' => $certificate->public_code]);
    }

    public function print(Request $request, string $code): Response
    {
        $certificate = DB::table('attendance_certificates')->where('public_code', $code)
            ->where('user_id', $this->authenticatedUser($request)->id)->whereNull('revoked_at')->first();
        abort_unless($certificate !== null, 404);

        return response()->view('certificate', compact('certificate'))->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function verify(string $code): JsonResponse
    {
        $certificate = DB::table('attendance_certificates as c')->join('organizations as o', 'o.id', '=', 'c.organization_id')
            ->join('events as e', fn ($join) => $join->on('e.id', '=', 'c.event_id')->on('e.organization_id', '=', 'c.organization_id'))
            ->where('c.public_code', $code)->whereNull('c.revoked_at')->where('o.status', 'active')
            ->where('e.status', 'completed')->first(['e.visibility', 'c.event_title', 'c.issuer_name', 'c.issued_at']);
        abort_unless($certificate !== null, 404);
        $public = $certificate->visibility === 'public';

        return response()->json([
            'valid' => true, 'issued_on' => substr($certificate->issued_at, 0, 10),
            'event' => $public ? $certificate->event_title : null,
            'issuer' => $public ? $certificate->issuer_name : null,
            'note' => 'This endpoint verifies the certificate code, not the holder’s identity.',
        ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function revoke(Request $request, Event $event, string $code, ManageCertificates $service): Response
    {
        $service->revoke($event, $code, (int) $this->authenticatedUser($request)->id);

        return response()->noContent();
    }
}
