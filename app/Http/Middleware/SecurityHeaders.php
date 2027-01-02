<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        return $this->apply($request, $next($request));
    }

    public function apply(Request $request, Response $response): Response
    {
        $portal = $this->isPortalRequest($request);

        $response->headers->set('Content-Security-Policy', $this->contentSecurityPolicy());
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set(
            'Referrer-Policy',
            $portal ? 'no-referrer' : 'strict-origin-when-cross-origin',
        );
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()');

        if ($portal) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

            $cacheControl = (string) $response->headers->get('Cache-Control', '');

            if (! str_contains(strtolower($cacheControl), 'no-store')) {
                $response->headers->set('Cache-Control', 'no-store');
            }
        }

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    private function isPortalRequest(Request $request): bool
    {
        return $request->is('s', 's/*', 'portal', 'portal/*');
    }

    private function contentSecurityPolicy(): string
    {
        $script = "'self'";
        $connect = "'self'";

        if (app()->isLocal() && ! app()->isProduction()) {
            $script .= " 'unsafe-eval'";
            $connect .= ' ws://localhost:* http://localhost:*';
        }

        return implode('; ', [
            "default-src 'self'",
            "script-src {$script}",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data:",
            "font-src 'self'",
            "connect-src {$connect}",
            "frame-ancestors 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ]);
    }
}
