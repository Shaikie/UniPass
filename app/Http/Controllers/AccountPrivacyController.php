<?php

namespace App\Http\Controllers;

use App\Domain\Privacy\AccountErasure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class AccountPrivacyController
{
    public function show(Request $request)
    {
        $user = $request->user();
        $entry = DB::table('account_erasure_requests')->where('user_id', $user->id)->latest('id')->first(['id', 'status', 'created_at', 'reviewed_at']);

        return Inertia::render('AccountPrivacy', ['user' => $user->only('name'), 'entry' => $entry]);
    }

    public function export(Request $request)
    {
        $request->validate(['password' => 'required|string|current_password']);
        $user = $request->user();
        $profile = $user->only(['name', 'email', 'email_verified_at', 'created_at']);
        $id = (int) $user->id;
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
                    echo $separator.json_encode($row, $flags);
                    $separator = ',';
                }
                echo ']';
            }
            echo '}';
        }, 'unipass-account-data.json', ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'private, no-store']);
    }

    public function requestErasure(Request $request, AccountErasure $erasure)
    {
        $request->validate(['password' => 'required|string|current_password']);

        return response()->json($erasure->request((int) $request->user()->id), 201);
    }

    public function withdraw(Request $request, int $entry, AccountErasure $erasure)
    {
        $request->validate(['password' => 'required|string|current_password']);
        abort_unless($erasure->withdraw((int) $request->user()->id, $entry), 404);

        return response()->json(['status' => 'withdrawn']);
    }
}
