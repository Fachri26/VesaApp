<?php

namespace Tests\Feature\Scope;

use Tests\TestCase;

class NoOutOfScopeDependenciesTest extends TestCase
{
    private const GUIDE = 'Fitur ini di luar lingkup MVP. Perbarui docs/SCOPE.md dan minta keputusan pemilik sebelum menambah dependensi gateway pembayaran atau multi-tenant.';

    public function test_manifes_tidak_memuat_sdk_payment_gateway_atau_multi_tenant(): void
    {
        $composer = $this->composerManifest();
        $package = $this->packageManifest();

        $this->assertSame([], $this->dependencyViolations($composer, $package), self::GUIDE);

        $negativeComposer = $composer;
        $negativeComposer['require']['midtrans/midtrans-php'] = '^1.0';
        $this->assertNotEmpty($this->dependencyViolations($negativeComposer, $package), self::GUIDE);

        $negativeTenant = $composer;
        $negativeTenant['require']['stancl/tenancy'] = '^3.0';
        $this->assertNotEmpty($this->dependencyViolations($negativeTenant, $package), self::GUIDE);

        $negativePackage = $package;
        $negativePackage['dependencies']['@stripe/stripe-js'] = '^1.0';
        $this->assertNotEmpty($this->dependencyViolations($composer, $negativePackage), self::GUIDE);
    }

    public function test_config_dan_dokumen_scope_mencatat_batas_lingkup(): void
    {
        $outOfScope = config('vesa.out_of_scope');
        $this->assertIsArray($outOfScope);

        foreach ([
            'jual_beli_laptop_bekas',
            'multi_tenant',
            'pembayaran_online',
            'persetujuan_klien_portal',
        ] as $key) {
            $this->assertArrayHasKey($key, $outOfScope);
            $this->assertIsString($outOfScope[$key]);
            $this->assertNotSame('', trim($outOfScope[$key]));
        }

        $scopePath = base_path('docs/SCOPE.md');
        $this->assertFileExists($scopePath);
        $scope = mb_strtolower((string) file_get_contents($scopePath));

        foreach ([
            'foto unit',
            'voice note',
            'jual-beli laptop bekas',
            'multi-tenant',
            'pembayaran online',
            'persetujuan klien lewat portal',
            'fr-op-02',
            'fr-op-05',
            'fr-un-04',
            'fr-op-03',
            'fr-op-04',
            'fr-un-06',
            'fr-pk-03',
            'persetujuan estimasi manual',
            'kelebihan bayar',
            'penjualan langsung',
            'portal baca-saja',
            'margin per item',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $scope, 'docs/SCOPE.md harus memuat: '.$phrase);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function composerManifest(): array
    {
        return json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function packageManifest(): array
    {
        return json_decode((string) file_get_contents(base_path('package.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $composer
     * @param  array<string, mixed>  $package
     * @return list<string>
     */
    private function dependencyViolations(array $composer, array $package): array
    {
        $names = array_merge(
            array_keys(is_array($composer['require'] ?? null) ? $composer['require'] : []),
            array_keys(is_array($composer['require-dev'] ?? null) ? $composer['require-dev'] : []),
            array_keys(is_array($package['dependencies'] ?? null) ? $package['dependencies'] : []),
            array_keys(is_array($package['devDependencies'] ?? null) ? $package['devDependencies'] : []),
        );

        $violations = [];

        foreach ($names as $name) {
            if (preg_match('/(midtrans|xendit|stripe|paypal|doku|oypay|ipaymu|nicepay|qris|payment|gateway|tenant|tenancy|landlord|stancl|spatie\/multitenancy)/i', (string) $name) === 1) {
                $violations[] = (string) $name;
            }
        }

        return array_values(array_unique($violations));
    }
}
