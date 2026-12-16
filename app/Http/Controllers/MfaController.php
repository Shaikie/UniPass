<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Identity\AccountMfa;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class MfaController extends Controller
{
    public const CHALLENGE = 'mfa_login';

    public const RECENT = 'mfa_authenticated';

    public function __construct(private readonly AccountMfa $mfa, private readonly AuditRecorder $audit) {}

    public function settings(Request $request): Response
    {
        $response = Inertia::render('MfaSettings', [
            'user' => $this->authenticatedUser($request)->only(['name']),
            'verified' => $this->authenticatedUser($request)->hasVerifiedEmail(),
            'googleAvailable' => GoogleAccessController::available(),
            'googleLinked' => (bool) $this->authenticatedUser($request)->google_subject,
            'googleError' => $request->session()->get('errors')?->first('google'),
            'enabled' => (bool) $this->authenticatedUser($request)->mfa_enabled_at,
            'loginActivity' => DB::table('audit_logs')
                ->where('actor_id', $this->authenticatedUser($request)->id)->where('entity_type', User::class)
                ->where('entity_id', (string) $this->authenticatedUser($request)->id)
                ->whereIn('action', ['account.login', 'account.login.google', 'account.login.mfa', 'account.logout'])
                ->where('created_at', '>=', now()->subDays(30))->latest('id')->limit(20)
                ->get(['action', 'created_at'])->map(fn ($entry) => [
                    'action' => $entry->action,
                    'at' => Carbon::parse($entry->created_at)->toIso8601String(),
                ]),
            'canRevokeOtherSessions' => config('session.driver') === 'database',
            'forceSignIn' => (bool) $this->authenticatedUser($request)->mfa_enabled_at && (int) $request->session()->get(self::RECENT) !== (int) $this->authenticatedUser($request)->id,
        ])->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function revokeOtherSessions(Request $request): Response
    {
        abort_unless(config('session.driver') === 'database', 409, __('Session management is not configured.'));
        $data = $request->validate(['password' => 'required|string|max:256']);
        $account = $this->authenticatedUser($request);
        if (! Hash::check($data['password'], $account->getAuthPassword())) {
            throw ValidationException::withMessages(['password' => __('Incorrect password.')]);
        }
        DB::transaction(function () use ($account, $request) {
            $account->setRememberToken(Str::random(60));
            $account->save();
            DB::table(config('session.table', 'sessions'))->where('user_id', $account->id)
                ->where('id', '!=', $request->session()->getId())->delete();
            $this->audit->record('account.sessions.revoked', User::class, (int) $account->id);
        });

        return response()->noContent();
    }

    public function begin(Request $request): JsonResponse
    {
        $account = $this->authenticatedUser($request);
        abort_unless($account->hasVerifiedEmail(), 403, __('Verify your email before enabling two-step verification.'));
        abort_if($account->mfa_enabled_at !== null, 409, __('Two-step verification is already enabled.'));
        $data = $request->validate(['password' => 'required|string|max:256']);
        if (! Hash::check($data['password'], $account->getAuthPassword())) {
            throw ValidationException::withMessages(['password' => __('Incorrect password.')]);
        }
        $secret = $this->mfa->newSecret();
        $request->session()->put('mfa_enrollment', [
            'id' => $account->id, 'secret' => Crypt::encryptString($secret),
            'expires' => now()->addMinutes(5)->getTimestamp(), 'credential' => AccountMfa::credentialFingerprint($account),
        ]);

        return response()->json(['secret' => $secret, 'uri' => $this->mfa->uri($account, $secret)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function enable(Request $request): JsonResponse
    {
        $account = $this->authenticatedUser($request);
        abort_unless($account->hasVerifiedEmail(), 403);
        $data = $request->validate(['code' => 'required|string|size:6']);
        $enrollment = $request->session()->get('mfa_enrollment');
        abort_unless($enrollment && (int) $enrollment['id'] === (int) $account->id && $enrollment['expires'] >= now()->getTimestamp(), 409, __('Start setup again.'));
        $recovery = $this->mfa->enable((int) $account->id, Crypt::decryptString($enrollment['secret']), $data['code'], $enrollment['credential']);
        // Remove any password-only sessions, including remembered authentication cookies.
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $account->id)->delete();
        }
        $account->forceFill(['remember_token' => Str::random(60)])->save();
        Auth::login($account->refresh(), false);
        $request->session()->forget('mfa_enrollment');
        $request->session()->regenerate();
        $request->session()->put(self::RECENT, (int) $account->id);

        return response()->json(['recoveryCodes' => $recovery])->header('Cache-Control', 'private, no-store');
    }

    public function challenge(Request $request): Response
    {
        if (! $this->pending($request)) {
            return redirect()->route('login');
        }

        $response = Inertia::render('MfaChallenge')->toResponse($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function complete(Request $request): RedirectResponse
    {
        $pending = $this->pending($request);
        if (! $pending) {
            return redirect()->route('login');
        }
        $data = $request->validate(['code' => 'required|string|max:30']);
        $account = $this->mfa->authenticate((int) $pending['id'], $pending['credential'], trim($data['code']));
        if (! $account) {
            throw ValidationException::withMessages(['code' => __('That code is invalid or has already been used.')]);
        }
        $request->session()->forget(self::CHALLENGE);
        Auth::login($account, false);
        $request->session()->regenerate();
        $request->session()->put(self::RECENT, (int) $account->id);
        $this->audit->record('account.login.mfa', User::class, (int) $account->id);

        return redirect()->intended('/dashboard');
    }

    /** @return array{id: int, credential: string, expires: int}|null */
    private function pending(Request $request): ?array
    {
        $pending = $request->session()->get(self::CHALLENGE);

        if (! is_array($pending) || ! is_int($pending['id'] ?? null) || ! is_string($pending['credential'] ?? null)
            || ! is_int($pending['expires'] ?? null) || $pending['expires'] < now()->getTimestamp()) {
            return null;
        }

        return ['id' => $pending['id'], 'credential' => $pending['credential'], 'expires' => $pending['expires']];
    }
}
