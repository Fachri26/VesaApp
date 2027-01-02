<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandlePortalInertiaRequests extends Middleware
{
    protected $rootView = 'portal';

    public function handle(Request $request, Closure $next): Response
    {
        // Shared props admin bersifat statis di ResponseFactory; bersihkan agar
        // auth.user, nav.reviewCount, dan bot.health tidak pernah ikut ke portal.
        Inertia::flushShared();

        return parent::handle($request, $next);
    }
}
