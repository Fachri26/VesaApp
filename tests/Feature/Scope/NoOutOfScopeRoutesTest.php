<?php

namespace Tests\Feature\Scope;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class NoOutOfScopeRoutesTest extends TestCase
{
    private const GUIDE = 'Fitur ini di luar lingkup MVP. Perbarui docs/SCOPE.md dan minta keputusan pemilik sebelum menambah route tulis portal, gateway pembayaran, atau tenant.';

    public function test_semua_route_portal_yang_ada_hanya_get_dan_head(): void
    {
        $routes = $this->actualRoutes();
        $portalNamed = array_values(array_filter(
            $routes,
            static fn (array $route): bool => str_starts_with($route['name'], 'portal.'),
        ));

        $this->assertNotEmpty($portalNamed, 'Route portal.* harus terdaftar untuk diperiksa.');
        $names = array_column($portalNamed, 'name');
        $this->assertContains('portal.show', $names);
        $this->assertContains('portal.document.redirect', $names);
        $this->assertContains('portal.document.file', $names);

        foreach ($portalNamed as $route) {
            $this->assertSame([], $this->writeMethodViolations($route['methods']), self::GUIDE.' Route: '.$route['name']);
        }

        $this->assertSame([], $this->portalWriteRouteViolations($routes), self::GUIDE);
    }

    public function test_tidak_ada_route_gateway_atau_tenant(): void
    {
        $routes = $this->actualRoutes();

        $this->assertSame([], $this->gatewayOrTenantRouteViolations($routes), self::GUIDE);

        $negativePortalWrite = array_merge($routes, [[
            'methods' => ['POST'],
            'uri' => 'portal/{token}/setuju',
            'name' => 'portal.approve',
        ]]);
        $this->assertNotEmpty($this->portalWriteRouteViolations($negativePortalWrite), self::GUIDE);

        $negativeGateway = array_merge($routes, [[
            'methods' => ['POST'],
            'uri' => 'webhook/midtrans',
            'name' => 'payment.callback',
        ]]);
        $this->assertNotEmpty($this->gatewayOrTenantRouteViolations($negativeGateway), self::GUIDE);

        $negativeTenant = array_merge($routes, [[
            'methods' => ['GET'],
            'uri' => 'tenant/{tenant}/beranda',
            'name' => 'tenant.home',
        ]]);
        $this->assertNotEmpty($this->gatewayOrTenantRouteViolations($negativeTenant), self::GUIDE);
    }

    /**
     * @return list<array{methods: list<string>, uri: string, name: string}>
     */
    private function actualRoutes(): array
    {
        return array_map(
            static fn ($route): array => [
                'methods' => array_values($route->methods()),
                'uri' => (string) $route->uri(),
                'name' => (string) $route->getName(),
            ],
            Route::getRoutes()->getRoutes(),
        );
    }

    /**
     * @param  list<string>  $methods
     * @return list<string>
     */
    private function writeMethodViolations(array $methods): array
    {
        return array_values(array_filter(
            $methods,
            static fn (string $method): bool => ! in_array(strtoupper($method), ['GET', 'HEAD'], true),
        ));
    }

    /**
     * @param  list<array{methods: list<string>, uri: string, name: string}>  $routes
     * @return list<string>
     */
    private function portalWriteRouteViolations(array $routes): array
    {
        $violations = [];

        foreach ($routes as $route) {
            $isPortal = str_starts_with($route['name'], 'portal.')
                || preg_match('/^(s|portal)(\/|$)/i', $route['uri']) === 1;

            if (! $isPortal) {
                continue;
            }

            $writeMethods = $this->writeMethodViolations($route['methods']);
            if ($writeMethods !== []) {
                $violations[] = implode('|', $writeMethods).' '.$route['uri'].' ('.$route['name'].')';
            }
        }

        return $violations;
    }

    /**
     * @param  list<array{methods: list<string>, uri: string, name: string}>  $routes
     * @return list<string>
     */
    private function gatewayOrTenantRouteViolations(array $routes): array
    {
        $violations = [];

        foreach ($routes as $route) {
            $target = $route['uri'].' '.$route['name'];

            if (preg_match('/(gateway|midtrans|xendit|qris|payment[_-]?callback|tenant|organisasi|organization)/i', $target) === 1) {
                $violations[] = implode('|', $route['methods']).' '.$route['uri'].' ('.$route['name'].')';
            }
        }

        return $violations;
    }
}
