<?php

namespace App\Http\Controllers;

use App\Domain\Notifications\EssentialNotices;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class AccountAccessController extends Controller
{
    public function forgot(): InertiaResponse
    {
        return Inertia::render('AccountAccess', ['mode' => 'forgot', 'status' => session('access_status')]);
    }

    public function sendReset(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|email|max:255']);
        Password::sendResetLink($data);

        return back()->with('access_status', 'If an account uses that email, a reset link will be sent.');
    }

    public function reset(Request $request, string $token): InertiaResponse
    {
        return Inertia::render('AccountAccess', ['mode' => 'reset', 'token' => $token, 'email' => $request->query('email', '')]);
    }

    public function savePassword(Request $request): RedirectResponse
    {
        $data = $request->validate(['email' => 'required|email', 'token' => 'required|string', 'password' => 'required|string|min:12|max:72|confirmed']);
        $status = Password::reset($data, function (User $user, string $password) {
            DB::transaction(function () use ($user, $password) {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                if (config('session.driver') === 'database') {
                    DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
                }
                app(EssentialNotices::class)->security((int) $user->id, 'password-reset:'.hash('sha256', (string) $user->remember_token),
                    'Password changed', 'Your UniPass password was reset. If you did not request this, contact university support.');
            }, 3);
            event(new PasswordReset($user));
        });

        return $status === Password::PASSWORD_RESET ? redirect()->route('login') : back()->withErrors(['email' => __('The link is invalid or has expired. Request a new one.')]);
    }

    public function verification(): InertiaResponse
    {
        return Inertia::render('AccountAccess', ['mode' => 'verify', 'status' => session('access_status')]);
    }

    public function sendVerification(Request $request): RedirectResponse
    {
        $user = $this->authenticatedUser($request);
        if (! $user->hasVerifiedEmail()) {
            $user->sendEmailVerificationNotification();
        }

        return back()->with('access_status', 'If your address is not verified, a verification link will be sent.');
    }

    public function verify(EmailVerificationRequest $request): RedirectResponse
    {
        $request->fulfill();

        return redirect('/dashboard');
    }
}
