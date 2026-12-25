<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceSessionTimeout
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()) {
            return $next($request);
        }

        $session = $request->session();
        $now = now()->getTimestamp();
        $loginAt = $session->get('auth.login_at');
        $lastActivity = $session->get('auth.last_activity');

        if (! is_int($loginAt) || ! is_int($lastActivity)) {
            $session->put([
                'auth.login_at' => $now,
                'auth.last_activity' => $now,
            ]);

            return $next($request);
        }

        $idleLimit = (int) config('session.admin_idle_minutes', 30) * 60;
        $absoluteLimit = (int) config('session.admin_absolute_hours', 12) * 3600;

        if (($now - $lastActivity) > $idleLimit || ($now - $loginAt) > $absoluteLimit) {
            Auth::logout();
            $session->invalidate();
            $session->regenerateToken();

            return redirect()->route('login');
        }

        $session->put('auth.last_activity', $now);

        return $next($request);
    }
}
