<?php

namespace Tests\Feature\Scope;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NoOutOfScopeSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const GUIDE = 'Fitur ini di luar lingkup MVP. Perbarui docs/SCOPE.md dan minta keputusan pemilik sebelum menambah skema tenant, gateway pembayaran, persetujuan klien portal, atau jual-beli bekas.';

    public function test_skema_tidak_memuat_tabel_dan_kolom_terlarang(): void
    {
        $schema = $this->actualSchema();

        $this->assertSame([], $this->schemaViolations($schema), self::GUIDE);
    }

    public function test_negatif_kolom_tenant_id_dan_tabel_gateway_serta_ability_terdeteksi(): void
    {
        $base = $this->actualSchema();

        $withTenantId = $base;
        $withTenantId['columns']['clients'][] = 'tenant_id';
        $this->assertNotEmpty($this->schemaViolations($withTenantId), self::GUIDE);

        $withGatewayTable = $base;
        $withGatewayTable['tables'][] = 'payment_transactions';
        $this->assertNotEmpty($this->schemaViolations($withGatewayTable), self::GUIDE);

        $withAbility = $base;
        $withAbility['columns']['access_tokens'][] = 'ability';
        $this->assertNotEmpty($this->schemaViolations($withAbility), self::GUIDE);
    }

    /**
     * @return array{tables: list<string>, columns: array<string, list<string>>}
     */
    private function actualSchema(): array
    {
        $tableRows = DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE'");
        $columnRows = DB::select("SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = 'public'");

        $tables = [];
        foreach ($tableRows as $row) {
            $tables[] = (string) $row->table_name;
        }

        $columns = [];
        foreach ($columnRows as $row) {
            $columns[(string) $row->table_name][] = (string) $row->column_name;
        }

        return [
            'tables' => array_values(array_unique($tables)),
            'columns' => $columns,
        ];
    }

    /**
     * @param  array{tables: list<string>, columns: array<string, list<string>>}  $schema
     * @return list<string>
     */
    private function schemaViolations(array $schema): array
    {
        $violations = [];

        foreach ($schema['tables'] as $table) {
            if (preg_match('/^(tenants?|organizations?|workspaces?|payment_transactions|gateway_.*|client_approvals|trade_in.*|used_laptop.*)$/i', $table) === 1) {
                $violations[] = "tabel {$table}";
            }
        }

        foreach ($schema['columns'] as $table => $columns) {
            foreach ($columns as $column) {
                if (preg_match('/tenant_id|organization_id|workspace_id/i', $column) === 1) {
                    $violations[] = "{$table}.{$column}";
                }

                if (preg_match('/gateway/i', $column) === 1) {
                    $violations[] = "{$table}.{$column}";
                }

                if (preg_match('/trade_in|used_laptop/i', $column) === 1) {
                    $violations[] = "{$table}.{$column}";
                }

                if (preg_match('/approval/i', $column) === 1) {
                    $violations[] = "{$table}.{$column}";
                }

                if ($table === 'access_tokens' && preg_match('/^(ability|abilities|scope|scopes|permission|permissions)$/i', $column) === 1) {
                    $violations[] = "{$table}.{$column}";
                }

                if ($table === 'payments' && preg_match('/transaction|gateway|external|provider|qris/i', $column) === 1) {
                    $violations[] = "{$table}.{$column}";
                }

                if ($table === 'documents' && preg_match('/tenant|gateway|approval/i', $column) === 1) {
                    $violations[] = "{$table}.{$column}";
                }
            }
        }

        return array_values(array_unique($violations));
    }
}
