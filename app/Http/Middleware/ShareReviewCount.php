<?php

namespace App\Http\Middleware;

use App\Enums\ScheduleStatus;
use App\Models\Schedule;
use App\Services\Review\ReviewQueue;
use App\Support\Wib;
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
                    'todayScheduleCount' => $this->todayScheduleCount(),
                ],
            ]);
        }

        return $next($request);
    }

    private function todayScheduleCount(): int
    {
        $today = Wib::today();

        return Schedule::query()
            ->whereNull('deleted_at')
            ->where('status', '!=', ScheduleStatus::Dibatalkan->value)
            ->where('starts_at', '>=', Wib::toUtc($today))
            ->where('starts_at', '<', Wib::toUtc($today->addDay()))
            ->count();
    }
}
