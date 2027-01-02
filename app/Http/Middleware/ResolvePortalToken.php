<?php

namespace App\Http\Middleware;

use App\Services\Portal\PortalTokenService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolvePortalToken
{
    public function __construct(
        private readonly PortalTokenService $tokens,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plain = (string) $request->route('token');
        $token = $this->tokens->resolve($plain);

        if ($token === null) {
            return response('Tautan tidak berlaku', 404, [
                'Content-Type' => 'text/plain; charset=UTF-8',
            ]);
        }

        $request->attributes->set('portal_token', $token);

        return $next($request);
    }
}
