<?php

namespace Tests\Feature\Deploy;

use Tests\TestCase;

class DeploymentConfigTest extends TestCase
{
    public function test_provision_script_hardens_ssh_firewall_and_services_idempotently(): void
    {
        $script = file_get_contents(base_path('deploy/provision.sh'));

        $this->assertStringContainsString('set -euo pipefail', $script);
        $this->assertStringContainsString('PermitRootLogin no', $script);
        $this->assertStringContainsString('PasswordAuthentication no', $script);
        $this->assertStringContainsString('PubkeyAuthentication yes', $script);

        $sshRule = strpos($script, 'ufw allow 22/tcp');
        $httpRule = strpos($script, 'ufw allow 80/tcp');
        $httpsRule = strpos($script, 'ufw allow 443/tcp');
        $firewallEnable = strpos($script, 'ufw --force enable');
        $this->assertNotFalse($sshRule);
        $this->assertNotFalse($firewallEnable);
        $this->assertLessThan($firewallEnable, $sshRule);
        $this->assertLessThan($firewallEnable, $httpRule);
        $this->assertLessThan($firewallEnable, $httpsRule);

        $this->assertStringContainsString('fail2ban', $script);
        $this->assertStringContainsString('unattended-upgrades', $script);
        $this->assertStringContainsString('listen_addresses = \'localhost\'', $script);
        $this->assertStringContainsString('password_encryption = scram-sha-256', $script);

        $this->assertStringContainsString('useradd --system', $script);
        $this->assertStringContainsString('chmod 600 "$APP_DIR/.env"', $script);
        $this->assertStringContainsString('install -m 600 -o "$APP_USER"', $script);
        $this->assertStringNotContainsString('composer install', $script);

        $this->assertStringContainsString('(RAM_MB - 768) / 50', $script);
        $this->assertStringContainsString('PM_MAX_CHILDREN', $script);
        $this->assertStringContainsString('swapon /swapfile', $script);
        $this->assertStringContainsString('systemctl enable --now postgresql', $script);
        $this->assertStringContainsString('psql -X -v ON_ERROR_STOP=1 -f "$SCRIPT_DIR/postgres/roles.sql.tpl"', $script);
        $this->assertStringContainsString('runuser --preserve-environment -u postgres --', $script);
        $this->assertStringContainsString('export VESA_DB_NAME VESA_DB_MIGRATOR_PASSWORD VESA_DB_APP_PASSWORD', $script);
        $this->assertStringNotContainsString('VESA_DB_APP_PASSWORD" >', $script);
        $this->assertStringNotContainsString('echo "$VESA_DB_', $script);
    }

    public function test_nginx_serves_only_public_front_controller_and_redacts_portal_tokens(): void
    {
        $nginx = file_get_contents(base_path('deploy/nginx/vesa.conf'));

        $this->assertStringContainsString('ssl_protocols TLSv1.2 TLSv1.3;', $nginx);
        $this->assertStringContainsString('Strict-Transport-Security', $nginx);
        $this->assertStringContainsString('server_tokens off;', $nginx);
        $this->assertStringContainsString('client_max_body_size', $nginx);
        $this->assertStringContainsString('root {{APP_DIR}}/public;', $nginx);

        $this->assertStringContainsString('~^/s/ /s/[REDACTED];', $nginx);
        $this->assertStringContainsString('~^/portal/ /portal/[REDACTED];', $nginx);
        $this->assertStringContainsString('access_log /var/log/nginx/vesa.access.log vesa_redacted;', $nginx);

        $this->assertMatchesRegularExpression('/location\s+~\s+\/\\\\\.\(\?!well-known\)/', $nginx);
        $this->assertStringContainsString('location ~* ^/(storage|uploads|unggahan)/.*\.(php|phtml|phar)', $nginx);
        $this->assertStringNotContainsString('location ^~ /storage/', $nginx);
        $this->assertStringNotContainsString('location ^~ /uploads/', $nginx);
        $this->assertStringNotContainsString('location ^~ /unggahan/', $nginx);
        $this->assertStringContainsString('location = /index.php', $nginx);
        $this->assertStringContainsString('fastcgi_hide_header X-Powered-By;', $nginx);
        $this->assertStringContainsString('location ~ \.php$', $nginx);

        $fastcgiLocations = preg_match_all('/fastcgi_pass\s+/', $nginx);
        $this->assertSame(1, $fastcgiLocations);
        $this->assertStringContainsString('try_files $uri $uri/ /index.php?$query_string;', $nginx);
        $this->assertStringNotContainsString('/var/www/vesa/.env', $nginx);
    }

    public function test_pola_map_nginx_meredaksi_token_pada_path_portal_dan_s(): void
    {
        $nginx = file_get_contents(base_path('deploy/nginx/vesa.conf'));
        $this->assertSame(1, preg_match('/map\s+\$uri\s+\$vesa_log_uri\s*\{(?<map>[^}]*)\}/s', $nginx, $mapBlock));
        $map = $mapBlock['map'];

        $this->assertSame(1, preg_match('/~(\^\/s\/)\s+(\S+);/', $map, $sRule));
        $this->assertSame(1, preg_match('/~(\^\/portal\/)\s+(\S+);/', $map, $portalRule));

        $sPattern = '~'.$sRule[1].'~';
        $portalPattern = '~'.$portalRule[1].'~';
        $token = str_repeat('A', 43);
        $cases = [
            '/s/'.$token => '/s/[REDACTED]',
            '/portal/'.$token.'/dokumen/12' => '/portal/[REDACTED]',
            '/portal/berkas/12' => '/portal/[REDACTED]',
        ];

        foreach ($cases as $uri => $expected) {
            $redacted = preg_match($portalPattern, $uri) === 1
                ? $portalRule[2]
                : (preg_match($sPattern, $uri) === 1 ? $sRule[2] : $uri);

            $this->assertSame($expected, $redacted);
            $this->assertStringNotContainsString($token, $redacted);
        }
    }

    public function test_php_fpm_and_supervisor_cron_are_sized_for_two_gb_vps(): void
    {
        $fpm = file_get_contents(base_path('deploy/php-fpm/vesa.conf'));

        $this->assertStringContainsString('[vesa]', $fpm);
        $this->assertStringContainsString('user = vesa', $fpm);
        $this->assertStringContainsString('pm.max_children = {{PM_MAX_CHILDREN}}', $fpm);
        $this->assertStringContainsString('php_admin_value[expose_php] = Off', $fpm);
        $this->assertStringContainsString('php_admin_value[opcache.enable] = 1', $fpm);
        $this->assertStringContainsString('php_admin_value[opcache.memory_consumption] = 128', $fpm);
        $this->assertStringContainsString('php_admin_value[opcache.max_accelerated_files] = 20000', $fpm);
        $this->assertStringContainsString('php_admin_value[memory_limit] = 256M', $fpm);

        $supervisor = file_get_contents(base_path('deploy/supervisor/vesa-worker.conf'));

        $this->assertStringContainsString('[program:vesa-worker]', $supervisor);
        $this->assertStringContainsString('artisan queue:work', $supervisor);
        $this->assertStringContainsString('[program:vesa-poll]', $supervisor);
        $this->assertStringContainsString('autostart={{POLL_AUTOSTART}}', $supervisor);
        $this->assertStringContainsString('user=vesa', $supervisor);
        $this->assertStringNotContainsString('TELEGRAM_BOT_TOKEN=', $supervisor);

        $cron = file_get_contents(base_path('deploy/cron/vesa-scheduler'));

        $this->assertStringContainsString('* * * * * vesa cd {{APP_DIR}} && /usr/bin/php{{PHP_VERSION}} artisan schedule:run', $cron);
        $this->assertStringContainsString('/var/log/vesa/scheduler.log', $cron);
    }

    public function test_postgres_roles_template_applies_least_privilege_grants(): void
    {
        $sql = file_get_contents(base_path('deploy/postgres/roles.sql.tpl'));

        $this->assertStringContainsString('\\set ON_ERROR_STOP on', $sql);
        $this->assertStringContainsString('CREATE ROLE vesa_migrator LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT', $sql);
        $this->assertStringContainsString('CREATE ROLE vesa_app LOGIN PASSWORD %L NOSUPERUSER NOCREATEDB NOCREATEROLE NOINHERIT', $sql);
        $this->assertStringContainsString('OWNER TO vesa_migrator', $sql);
        $this->assertStringContainsString('REVOKE ALL ON DATABASE :"vesa_db_name" FROM PUBLIC;', $sql);
        $this->assertStringContainsString('REVOKE ALL ON SCHEMA public FROM PUBLIC;', $sql);
        $this->assertStringContainsString('REVOKE CREATE ON SCHEMA public FROM vesa_app;', $sql);

        $this->assertStringContainsString('GRANT SELECT, INSERT ON TABLE public.audit_logs TO vesa_app;', $sql);
        $this->assertStringContainsString('GRANT SELECT, INSERT ON TABLE public.entry_versions TO vesa_app;', $sql);
        $this->assertStringNotContainsString('GRANT UPDATE ON TABLE public.audit_logs', $sql);
        $this->assertStringNotContainsString('GRANT DELETE ON TABLE public.audit_logs', $sql);

        $this->assertStringContainsString('REVOKE ALL ON TABLE public.document_edit_grants FROM PUBLIC, vesa_app;', $sql);
        $this->assertStringContainsString('GRANT SELECT ON TABLE public.document_snapshots TO vesa_app;', $sql);
        $this->assertStringContainsString('GRANT SELECT ON TABLE public.document_counters TO vesa_app;', $sql);
        $this->assertStringContainsString('GRANT SELECT, INSERT ON TABLE public.payments TO vesa_app;', $sql);
        $this->assertStringNotContainsString('GRANT UPDATE ON TABLE public.payments', $sql);
        $this->assertStringNotContainsString('GRANT DELETE ON TABLE public.payments', $sql);

        $this->assertStringContainsString('GRANT EXECUTE ON FUNCTION public.fn_document_finalize', $sql);
        $this->assertStringContainsString('GRANT EXECUTE ON FUNCTION public.fn_document_allocate_number', $sql);
        $this->assertStringContainsString('GRANT EXECUTE ON FUNCTION public.fn_payment_reverse', $sql);
        $this->assertStringNotContainsString('GRANT ALL ON ALL FUNCTIONS', $sql);
        $this->assertStringNotContainsString('GRANT ALL ON TABLE public.audit_logs TO vesa_app', $sql);
        $this->assertStringNotContainsString('GRANT ALL ON SCHEMA public TO vesa_app', $sql);
    }

    public function test_application_trusts_only_local_nginx_and_schedules_in_wib(): void
    {
        $bootstrap = file_get_contents(base_path('bootstrap/app.php'));

        $this->assertStringContainsString('$middleware->trustProxies(', $bootstrap);
        $this->assertStringContainsString("at: ['127.0.0.1', '::1']", $bootstrap);
        $this->assertStringContainsString('HEADER_X_FORWARDED_PROTO', $bootstrap);
        $this->assertStringContainsString('HEADER_X_FORWARDED_FOR', $bootstrap);

        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('Asia/Jakarta', config('app.schedule_timezone'));
    }
}
