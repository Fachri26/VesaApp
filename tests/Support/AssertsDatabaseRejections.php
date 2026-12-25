<?php

namespace Tests\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

trait AssertsDatabaseRejections
{
    protected function assertDatabaseRejects(callable $callback, string $sqlstate): void
    {
        try {
            DB::transaction(static fn () => $callback());
            $this->fail("Operasi database seharusnya ditolak dengan SQLSTATE {$sqlstate}.");
        } catch (QueryException $exception) {
            $this->assertSame($sqlstate, $exception->getCode());
        }
    }
}
