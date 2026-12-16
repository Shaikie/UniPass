<?php

namespace App\Http\Controllers;

use App\Domain\Audit\AuditRecorder;
use App\Domain\Identity\AccountMfa;
use App\Models\User;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GoogleProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as OAuthUser;

class GoogleAccessController extends Controller
{
    private const PURPOSE = 'google_oauth_intent';

    public function __construct(private readonly AuditRecorder $audit) {}

    public static function available(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'))
            && filled(config('services.google.redirect'))
            && (! app()->isProduction() || str_starts_with(config('services.google.redirect'), 'https://'));
    }

    public function start(Request $request): RedirectResponse
    {
        abort_unless(self::available(), 404);
        $request->session()->put(self::PURPOSE, ['mode' => 'login', 'expires' => now()->addMinutes(8)->getTimestamp()]);

        return $this->provider()->scopes(['openid', 'email'])->redirect();
    }

    public function startLink(Request $request): RedirectResponse
    {
        abort_unless(self::available(), 404);
        $user = $this->authenticatedUser($request);
        abort_unless($user->hasVerifiedEmail(), 403);
        abort_if($user->google_subject !== null, 409, __('This account is already linked.'));
        $data = $request->validate(['password' => 'required|string|max:256']);
        if (! Hash::check($data['password'], $user->getAuthPassword())) {
            throw ValidationException::withMessages(['password' => __('Incorrect password.')]);
        }
        $request->session()->put(self::PURPOSE, [
            'mode' => 'link', 'id' => $user->id, 'credential' => AccountMfa::credentialFingerprint($user),
            'expires' => now()->addMinutes(8)->getTimestamp(),
        ]);

        return $this->provider()->scopes(['openid', 'email'])->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        abort_unless(self::available(), 404);
        $intent = $request->session()->pull(self::PURPOSE);
        if (! $intent || $intent['expires'] < now()->getTimestamp() || $request->has('error')) {
            return $this->failure();
        }
        try {
            // Socialite checks the stored OAuth state. Never use stateless() here.
            $identity = $this->provider()->user();
        } catch (InvalidStateException|GuzzleException) {
            return $this->failure();
        }
        if (! $identity instanceof OAuthUser) {
            return $this->failure();
        }
        $profile = $identity->getRaw();
        $subject = $profile['sub'] ?? null;
        $email = $profile['email'] ?? null;
        $verified = $profile['email_verified'] ?? false;
        if (! is_string($subject) || ! preg_match('/^[A-Za-z0-9_-]{1,120}$/D', $subject)
            || ! is_string($email) || ($verified !== true && $verified !== 'true')) {
            return $this->failure();
        }
        if ($intent['mode'] === 'link') {
            $current = $request->user();
            if (! $current || (int) $current->id !== (int) $intent['id']) {
                return $this->failure();
            }
            try {
                DB::transaction(function () use ($intent, $current, $subject, $email) {
                    $account = User::query()->lockForUpdate()->findOrFail($current->id);
                    abort_unless($account->hasVerifiedEmail() && strcasecmp($account->email, $email) === 0
                        && hash_equals($intent['credential'], AccountMfa::credentialFingerprint($account)), 403, __('Use the verified email for your UniPass account.'));
                    abort_if($account->google_subject && ! hash_equals($account->google_subject, $subject), 409, __('Your account already has a Google sign-in.'));
                    $account->forceFill(['google_subject' => $subject])->save();
                    $this->audit->record('account.google.linked', User::class, (int) $account->id);
                }, 3);
            } catch (UniqueConstraintViolationException) {
                return redirect('/settings/security')->withErrors(['google' => __('That Google identity is linked to another account.')]);
            }

            return redirect('/settings/security');
        }
        if ($intent['mode'] !== 'login' || $request->user()) {
            return $this->failure();
        }
        $account = User::query()->where('google_subject', $subject)->first();
        if (! $account || ! $account->hasVerifiedEmail() || strcasecmp($account->email, $email) !== 0) {
            return $this->failure();
        }
        $request->session()->regenerate();
        $request->session()->forget([MfaController::RECENT, MfaController::CHALLENGE]);
        if ($account->mfa_enabled_at) {
            $request->session()->put(MfaController::CHALLENGE, [
                'id' => $account->id, 'credential' => AccountMfa::credentialFingerprint($account),
                'expires' => now()->addMinutes(5)->getTimestamp(),
            ]);

            return redirect()->route('mfa.challenge');
        }
        Auth::login($account, false);
        $this->audit->record('account.login.google', User::class, (int) $account->id);

        return redirect()->intended('/dashboard');
    }

    private function provider(): GoogleProvider
    {
        $provider = Socialite::driver('google');
        if (! $provider instanceof GoogleProvider) {
            throw new \LogicException('Google sign-in requires the Google OAuth provider.');
        }

        return $provider;
    }

    private function failure(): RedirectResponse
    {
        return redirect()->route('login')->withErrors(['google' => __('Google sign-in could not be completed. Sign in with your UniPass password to check the linked account.')]);
    }
}
