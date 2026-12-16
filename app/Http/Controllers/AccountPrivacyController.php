<?php

namespace App\Http\Controllers;

use App\Domain\Privacy\AccountErasure;
use App\Models\AcademicProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AccountPrivacyController extends Controller
{
    public function show(Request $request): InertiaResponse
    {
        $user = $this->authenticatedUser($request);
        $entry = DB::table('account_erasure_requests')->where('user_id', $user->id)->latest('id')->first(['id', 'status', 'created_at', 'reviewed_at']);

        return Inertia::render('AccountPrivacy', ['user' => $user->only('name'), 'entry' => $entry]);
    }

    public function export(Request $request): StreamedResponse
    {
        $request->validate(['password' => 'required|string|current_password']);
        $user = $this->authenticatedUser($request);
        $profile = $user->only(['name', 'email', 'email_verified_at', 'created_at']);
        $id = (int) $user->id;
        $profile['academic'] = AcademicProfile::details($id);
        $sections = [
            'memberships' => ['organization_id', 'status', 'created_at'],
            'student_verifications' => ['institution', 'student_number', 'status', 'created_at', 'reviewed_at'],
            'orders' => ['public_id', 'status', 'subtotal_minor', 'fee_minor', 'total_minor', 'currency', 'created_at'],
            'tickets' => ['event_id', 'status', 'created_at', 'used_at'],
            'contributions' => ['amount_minor', 'currency', 'anonymous', 'status', 'created_at'],
            'account_erasure_requests' => ['status', 'created_at', 'reviewed_at'],
        ];

        return response()->streamDownload(function () use ($profile, $id, $sections) {
            $flags = JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE;
            echo '{"profile":'.json_encode($profile, $flags);
            foreach ($sections as $table => $fields) {
                echo ','.json_encode($table, $flags).':[';
                $separator = '';
                foreach (DB::table($table)->where('user_id', $id)->select(['id', ...$fields])->lazyById(250) as $row) {
                    unset($row->id);
                    if ($table === 'student_verifications') {
                        $row->student_number = Crypt::decryptString($row->student_number);
                    }
                    echo $separator.json_encode($row, $flags);
                    $separator = ',';
                }
                echo ']';
            }
            echo '}';
        }, 'unipass-account-data.json', ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'private, no-store']);
    }

    public function requestErasure(Request $request, AccountErasure $erasure): JsonResponse
    {
        $request->validate(['password' => 'required|string|current_password']);

        return response()->json($erasure->request((int) $this->authenticatedUser($request)->id), 201);
    }

    public function withdraw(Request $request, int $entry, AccountErasure $erasure): JsonResponse
    {
        $request->validate(['password' => 'required|string|current_password']);
        abort_unless($erasure->withdraw((int) $this->authenticatedUser($request)->id, $entry), 404);

        return response()->json(['status' => 'withdrawn']);
    }
}
