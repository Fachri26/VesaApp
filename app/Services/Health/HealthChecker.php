<?php

namespace App\Services\Health;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

class HealthChecker
{
    /**
     * @return array{database: bool, disk: bool, queue: bool}
     */
    public function check(): array
    {
        return [
            'database' => $this->databaseOk(),
            'disk' => $this->diskOk(),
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
        $path = (string) config('vesa.health.disk_path', storage_path());

        if ($path === '' || ! is_dir($path)) {
            return false;
        }

        $free = @disk_free_space($path);

        if ($free === false) {
            return false;
        }

        return $free >= (int) config('vesa.health.min_free_bytes', 1_073_741_824);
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
}
