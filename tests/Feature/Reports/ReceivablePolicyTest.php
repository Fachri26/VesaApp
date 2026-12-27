<?php

namespace Tests\Feature\Reports;

use App\Policies\ReceivablePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\Payments\InteractsWithPayments;
use Tests\TestCase;

class ReceivablePolicyTest extends TestCase
{
    use InteractsWithPayments, RefreshDatabase;

    public function test_admin_boleh_melihat_piutang(): void
    {
        $admin = $this->admin();

        $this->assertTrue(Gate::forUser($admin)->allows('viewAny', ReceivablePolicy::class));
        $this->actingAs($admin)->get('/piutang')->assertOk();
    }

    public function test_non_admin_ditolak_403_untuk_piutang(): void
    {
        $developer = $this->developer();

        $this->assertTrue(Gate::forUser($developer)->denies('viewAny', ReceivablePolicy::class));
        $this->actingAs($developer)->get('/piutang')->assertForbidden();
    }
}
