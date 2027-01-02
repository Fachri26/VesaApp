<?php

namespace App\Services\Health;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Throwable;

class HealthChecker
{
    /**
     * @return array{database: bool, disk: bool, queue: bool}
     */
    public function check(): array
    {
        $disk = $this->diskOk();
        $this->warnIfDiskUsageHigh();

        return [
            'database' => $this->databaseOk(),
            'disk' => $disk,
            'queue' => $this->queueOk(),
        ];
    }

    public function isHealthy(): bool
    {
        return ! in_array(false, $this->check(), true);
    }

    public function databaseOk(): bool
    {
        try {
            DB::select('select 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function diskOk(): bool
    {
        $path = $this->diskPath();

        if ($path === null) {
            return false;
        }

        $free = @disk_free_space($path);

        if ($free === false) {
            return false;
        }

        return $free >= (int) config('vesa.health.min_free_bytes', 1_073_741_824);
    }

    public function diskUsagePercent(): ?float
    {
        $path = $this->diskPath();

        if ($path === null) {
            return null;
        }

        $total = @disk_total_space($path);
        $free = @disk_free_space($path);

        if ($total === false || $free === false || $total <= 0) {
            return null;
        }

        return round((($total - $free) / $total) * 100, 2);
    }

    public function diskWarning(): bool
    {
        $percent = $this->diskUsagePercent();

        if ($percent === null) {
            return false;
        }

        $threshold = (float) config('vesa.health.disk_warn_percent', 80);

        return $percent >= $threshold;
    }

    public function queueOk(): bool
    {
        try {
            Queue::connection()->size();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function diskPath(): ?string
    {
        $path = (string) config('vesa.health.disk_path', storage_path());

        if ($path === '' || ! is_dir($path)) {
            return null;
        }

        return $path;
    }

    private function warnIfDiskUsageHigh(): void
    {
        if (! $this->diskWarning()) {
            return;
        }

        Log::warning('Pemakaian disk mendekati batas VPS 25 GB.', [
            'usage_percent' => $this->diskUsagePercent(),
            'threshold_percent' => (float) config('vesa.health.disk_warn_percent', 80),
        ]);
    }
}
