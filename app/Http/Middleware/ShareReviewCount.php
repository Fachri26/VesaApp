<?php

namespace App\Http\Middleware;

use App\Services\Review\ReviewQueue;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ShareReviewCount
{
    public function __construct(
        private readonly ReviewQueue $queue,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() !== null) {
            Inertia::share([
                'nav' => [
                    'reviewCount' => $this->queue->counts()['total'],
                ],
            ]);
        }

        return $next($request);
    }
}
