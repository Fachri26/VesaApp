<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Support\AdminAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\RedirectResponse as SymfonyRedirectResponse;
use Throwable;

class GoogleAuthController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly AdminAccess $access,
    ) {}

    public function redirect(): SymfonyRedirectResponse|RedirectResponse
    {
        return Socialite::driver('google')->redirect();
    }

    public function callback(Request $request): RedirectResponse
    {
        try {
            $google = Socialite::driver('google')->user();
        } catch (Throwable $exception) {
            logger()->warning('Callback OAuth Google gagal', [
                'error' => class_basename($exception),
            ]);

            return redirect()->route('login')->withErrors([
                'email' => 'Login Google gagal. Silakan coba lagi.',
            ]);
        }

        $raw = $google->getRaw();

        if (filter_var($raw['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN) !== true) {
            abort(403);
        }

        $email = strtolower(trim((string) $google->getEmail()));

        if ($email === '') {
            abort(403);
        }

        $user = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if (! $user instanceof User || ! $this->access->allows($user)) {
            abort(403);
        }

        Auth::login($user);
        $request->session()->regenerate();

        $now = now()->getTimestamp();
        $request->session()->put([
            'auth.login_at' => $now,
            'auth.last_activity' => $now,
        ]);

        $this->audit->log($user->email, 'login', ['role' => $user->role]);

        return redirect()->intended(route('beranda'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
