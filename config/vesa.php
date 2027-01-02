<?php

return [
    'currency' => 'IDR',

    'timezone' => 'Asia/Jakarta',

    'retention' => [
        'raw_message_days' => 7,
        'masked_text_days' => 14,
        'failed_message_max_days' => 30,
        'parse_results_months' => 12,
        'unregistered_sender_days' => 30,
    ],

    'timeouts' => [
        'message_lease_minutes' => 2,
        'ack_delay_seconds' => 3,
        'confirmation_hours' => 12,
        'webhook_max_body_bytes' => 1_048_576,
        'queue_retry_delays_seconds' => [10, 30, 90],
        'outbound_lease_minutes' => 2,
    ],

    'queue' => [
        'max_attempts' => 3,
        'retry_delays_seconds' => [30, 120],
        'outbox_max_attempts' => 3,
        'outbox_retry_delays_seconds' => [30, 120],
    ],

    'thresholds' => [
        'message_long' => 3900,
        'max_questions' => 3,
        'nominal_confirm_below' => 100_000,
        'nominal_confirm_above' => 1_000_000,
    ],

    'parser' => [
        'abbreviations' => [
            'k' => 'ke',
            'dg' => 'dengan',
            'd' => 'di',
            'yg' => 'yang',
            'utk' => 'untuk',
            'blm' => 'belum',
            'sdh' => 'sudah',
            'tgl' => 'tanggal',
            'buat' => 'untuk',
        ],
        'ambiguous_abbreviations' => ['d', 'k'],
    ],

    'health' => [
        'disk_path' => env('VESA_HEALTH_DISK_PATH', storage_path()),
        'min_free_bytes' => (int) env('VESA_HEALTH_MIN_FREE_BYTES', 1_073_741_824),
        'disk_warn_percent' => (float) env('VESA_HEALTH_DISK_WARN_PERCENT', 80),
        'rate_limit_per_minute' => (int) env('VESA_HEALTH_RATE_LIMIT', 60),
    ],

    /*
     * Catatan fitur di luar lingkup MVP (T-060). Tidak ada kode fitur di balik
     * kunci ini; lihat docs/SCOPE.md dan minta keputusan pemilik sebelum
     * mengaktifkan salah satunya.
     */
    'out_of_scope' => [
        'jual_beli_laptop_bekas' => 'Di luar lingkup (FR-OP-04): jual-beli laptop bekas, trade-in, dan margin barang bekas.',
        'multi_tenant' => 'Di luar lingkup (FR-UN-06): satu instalasi satu usaha, tanpa tenant_id/organization_id/workspace_id.',
        'pembayaran_online' => 'Di luar lingkup (FR-PK-03): tanpa payment gateway, QRIS otomatis, webhook pembayaran, atau rekonsiliasi bank.',
        'persetujuan_klien_portal' => 'Di luar lingkup (FR-OP-03): portal klien baca-saja, persetujuan estimasi dicatat manual oleh teknisi/admin.',
    ],

    'export' => [
        'disk' => 'private',
        'staging_directory' => 'export-tmp',
        'directory' => 'exports',
        'retention_days' => (int) env('VESA_EXPORT_RETENTION_DAYS', 30),
        'keep_latest' => (int) env('VESA_EXPORT_KEEP_LATEST', 3),
        'encryption' => (string) env('VESA_BACKUP_ENCRYPTION', 'age'),
        'age_recipient' => (string) env('VESA_BACKUP_AGE_RECIPIENT', ''),
        'gpg_recipient' => (string) env('VESA_BACKUP_GPG_RECIPIENT', ''),
        'binaries' => [
            'pg_dump' => (string) env('VESA_PG_DUMP_BINARY', 'pg_dump'),
            'pg_restore' => (string) env('VESA_PG_RESTORE_BINARY', 'pg_restore'),
            'age' => (string) env('VESA_AGE_BINARY', 'age'),
            'age_keygen' => (string) env('VESA_AGE_KEYGEN_BINARY', 'age-keygen'),
            'gpg' => (string) env('VESA_GPG_BINARY', 'gpg'),
            'tar' => (string) env('VESA_TAR_BINARY', 'tar'),
        ],
    ],
];
