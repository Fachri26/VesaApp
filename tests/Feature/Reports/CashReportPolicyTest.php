<?php

namespace Tests\Feature\Reports;

use App\Policies\CashReportPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\Feature\Payments\InteractsWithPayments;
use Tests\TestCase;

class CashReportPolicyTest extends TestCase
{
    use CashReportFixtures, InteractsWithPayments, RefreshDatabase;

    public function test_admin_boleh_melihat_dan_mengekspor_rekap_kas(): void
    {
        $admin = $this->admin();

        $this->assertTrue(Gate::forUser($admin)->allows('view', CashReportPolicy::class));
        $this->assertTrue(Gate::forUser($admin)->allows('export', CashReportPolicy::class));

        $this->actingAs($admin)->get('/rekap-kas?bulan=2026-12')->assertOk();
        $this->actingAs($admin)->get('/rekap-kas/ekspor?bulan=2026-12&format=csv')->assertOk();
        $this->actingAs($admin)->get('/rekap-kas/ekspor?bulan=2026-12&format=xlsx')->assertOk();
        $this->actingAs($admin)->get('/rekap-kas/ekspor/csv?bulan=2026-12')->assertOk();
        $this->actingAs($admin)->get('/rekap-kas/ekspor/xlsx?bulan=2026-12')->assertOk();
    }

    public function test_non_admin_ditolak_403_untuk_halaman_dan_semua_ekspor(): void
    {
        $developer = $this->developer();

        $this->assertTrue(Gate::forUser($developer)->denies('view', CashReportPolicy::class));
        $this->assertTrue(Gate::forUser($developer)->denies('export', CashReportPolicy::class));

        $this->actingAs($developer)->get('/rekap-kas?bulan=2026-12')->assertForbidden();
        $this->actingAs($developer)->get('/rekap-kas/ekspor?bulan=2026-12&format=csv')->assertForbidden();
        $this->actingAs($developer)->get('/rekap-kas/ekspor?bulan=2026-12&format=xlsx')->assertForbidden();
        $this->actingAs($developer)->get('/rekap-kas/ekspor/xlsx?bulan=2026-12')->assertForbidden();
    }
}
