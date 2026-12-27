<?php

namespace Tests\Feature\Reports;

use App\Policies\DashboardPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\Payments\InteractsWithPayments;
use Tests\TestCase;

class DashboardPolicyTest extends TestCase
{
    use InteractsWithPayments, RefreshDatabase;

    public function test_admin_boleh_melihat_beranda(): void
    {
        $admin = $this->admin();

        $this->assertTrue(Gate::forUser($admin)->allows('view', DashboardPolicy::class));
        $this->actingAs($admin)->get('/beranda')->assertOk();
    }

    public function test_non_admin_ditolak_403_untuk_beranda(): void
    {
        $developer = $this->developer();

        $this->assertTrue(Gate::forUser($developer)->denies('view', DashboardPolicy::class));
        $this->actingAs($developer)->get('/beranda')->assertForbidden();
    }
}
