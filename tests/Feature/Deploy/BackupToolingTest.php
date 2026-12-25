<?php

namespace Tests\Feature\Deploy;

use Tests\TestCase;

class BackupToolingTest extends TestCase
{
    public function test_backup_script_dumps_encrypts_with_public_key_and_applies_retention(): void
    {
        $script = file_get_contents(base_path('deploy/backup.sh'));

        $this->assertStringContainsString('set -euo pipefail', $script);
        $this->assertStringContainsString('umask 077', $script);
        $this->assertStringNotContainsString('set -x', $script);
        $this->assertStringContainsString('pg_dump -Fc', $script);
        $this->assertStringContainsString('storage/app/private', $script);
        $this->assertStringContainsString('sha256sum database.pgdump private.tar.gz', $script);
        $this->assertStringContainsString('rowcounts.tsv', $script);
        $this->assertStringContainsString('age -r "$AGE_RECIPIENT"', $script);
        $this->assertStringContainsString('--encrypt', $script);
        $this->assertStringContainsString('VESA_BACKUP_AGE_RECIPIENT', $script);
        $this->assertStringContainsString('VESA_BACKUP_GPG_RECIPIENT', $script);
        $this->assertStringContainsString('VESA_BACKUP_RETENTION_DAYS:-30', $script);
        $this->assertStringContainsString('-mtime +"$RETENTION_DAYS" -delete', $script);
        $this->assertStringContainsString('vesa-backup-${DAY}.tar.${EXT}', $script);

        $this->assertStringContainsString('Kunci privat backup tidak boleh berada atau dipakai di VPS.', $script);
        $this->assertStringContainsString('--list-secret-keys', $script);
        $this->assertStringNotContainsString('age -d', $script);
        $this->assertStringNotContainsString('--decrypt', $script);
        $this->assertStringNotContainsString('age -i', $script);
    }

    public function test_restore_script_verifies_encryption_empty_db_row_counts_and_private_checksums(): void
    {
        $script = file_get_contents(base_path('deploy/restore-test.sh'));

        $this->assertStringContainsString('set -euo pipefail', $script);
        $this->assertStringContainsString('Memastikan backup tidak dapat didekripsi tanpa kunci', $script);
        $this->assertStringContainsString('age -d -o /dev/null "$BACKUP_FILE"', $script);
        $this->assertStringContainsString('--decrypt --output /dev/null "$BACKUP_FILE"', $script);
        $this->assertStringContainsString('age -d -i "$AGE_IDENTITY"', $script);
        $this->assertStringContainsString('sha256sum -c checksums.sha256', $script);
        $this->assertStringContainsString('tidak kosong', $script);
        $this->assertStringContainsString('pg_restore --no-owner --no-privileges --exit-on-error', $script);
        $this->assertStringContainsString('Jumlah baris $table tidak cocok', $script);
        $this->assertStringContainsString('sha256sum -c "$EXTRACT_DIR/private-files.sha256"', $script);
        $this->assertStringContainsString('RESTORE TEST OK', $script);
    }

    public function test_backup_units_run_daily_and_are_hardened(): void
    {
        $service = file_get_contents(base_path('deploy/systemd/vesa-backup.service'));
        $timer = file_get_contents(base_path('deploy/systemd/vesa-backup.timer'));

        $this->assertStringContainsString('Type=oneshot', $service);
        $this->assertStringContainsString('User=vesa', $service);
        $this->assertStringContainsString('ExecStart=/usr/bin/bash {{APP_DIR}}/deploy/backup.sh', $service);
        $this->assertStringContainsString('UMask=0077', $service);
        $this->assertStringContainsString('NoNewPrivileges=true', $service);
        $this->assertStringContainsString('ProtectSystem=strict', $service);
        $this->assertStringContainsString('ReadWritePaths=/var/backups/vesa', $service);

        $this->assertStringContainsString('OnCalendar=*-*-* 02:30:00', $timer);
        $this->assertStringContainsString('Persistent=true', $timer);
        $this->assertStringContainsString('Unit=vesa-backup.service', $timer);
        $this->assertStringContainsString('WantedBy=timers.target', $timer);
    }

    public function test_docs_cover_offsite_retention_restore_and_monitoring(): void
    {
        $backupDoc = file_get_contents(base_path('deploy/BACKUP.md'));
        $monitoringDoc = file_get_contents(base_path('deploy/monitoring/README.md'));
        $logrotate = file_get_contents(base_path('deploy/logrotate/vesa'));
        $provision = file_get_contents(base_path('deploy/provision.sh'));

        $this->assertStringContainsString('Kunci privat tidak pernah disimpan di VPS', $backupDoc);
        $this->assertStringContainsString('retensi 30 hari', strtolower($backupDoc));
        $this->assertStringContainsString('rsync', $backupDoc);
        $this->assertStringContainsString('Uji restore bulanan', $backupDoc);
        $this->assertStringContainsString('RESTORE TEST OK', $backupDoc);
        $this->assertStringContainsString('jangan pernah commit', strtolower($backupDoc));

        $this->assertStringContainsString('https://vesa.example.id/up', $monitoringDoc);
        $this->assertStringContainsString('{"status":"ok"}', $monitoringDoc);
        $this->assertStringContainsString('sebelum 25 GB penuh', $monitoringDoc);
        $this->assertStringContainsString('20 GB', $monitoringDoc);
        $this->assertStringContainsString('RAM', $monitoringDoc);
        $this->assertStringContainsString('Rotasi log', $monitoringDoc);

        $this->assertStringContainsString('/var/log/vesa/*.log', $logrotate);
        $this->assertStringContainsString('rotate 14', $logrotate);
        $this->assertStringContainsString('compress', $logrotate);

        $this->assertStringContainsString('/var/backups/vesa', $provision);
        $this->assertStringContainsString('/etc/logrotate.d/vesa', $provision);
        $this->assertStringContainsString('vesa-backup.timer', $provision);
        $this->assertStringContainsString('/etc/vesa/backup.env', $provision);
    }

    public function test_shell_scripts_pass_bash_syntax_check(): void
    {
        $bash = $this->findBash();

        if ($bash === null) {
            $this->markTestSkipped('bash tidak tersedia untuk memeriksa sintaks skrip.');
        }

        foreach (['deploy/backup.sh', 'deploy/restore-test.sh', 'deploy/provision.sh'] as $script) {
            $path = base_path($script);
            $output = [];
            $exitCode = 0;

            exec(escapeshellarg($bash).' -n '.escapeshellarg($path).' 2>&1', $output, $exitCode);

            $this->assertSame(0, $exitCode, $script.' gagal bash -n: '.implode("\n", $output));
        }
    }

    private function findBash(): ?string
    {
        $candidates = [
            'C:\\Program Files\\Git\\bin\\bash.exe',
            'C:\\Program Files\\Git\\usr\\bin\\bash.exe',
            '/bin/bash',
            '/usr/bin/bash',
        ];

        foreach ($candidates as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
