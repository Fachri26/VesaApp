<?php

namespace Tests\Acceptance\Support;

use App\Support\Wib;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

trait WibClock
{
    protected function freezeWib(string $wib): void
    {
        Carbon::setTestNow(Wib::parse($wib));
        CarbonImmutable::setTestNow(Wib::parse($wib));
    }

    protected function unfreezeWib(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
    }

    protected function wib(string $value): CarbonImmutable
    {
        return Wib::parse($value);
    }
}
