<?php

return [
    'provider' => env('AI_PROVIDER') ?: 'gemini',

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY', ''),
        'base_url' => env('GEMINI_BASE_URL') ?: 'https://generativelanguage.googleapis.com',
        'model' => env('GEMINI_MODEL') ?: 'gemini-2.5-flash-lite',
        'timeout_seconds' => (int) (env('AI_TIMEOUT_SECONDS') ?: 30),
        'connect_timeout_seconds' => (int) (env('AI_CONNECT_TIMEOUT_SECONDS') ?: 10),
        'max_output_tokens' => (int) (env('AI_MAX_OUTPUT_TOKENS') ?: 2048),
    ],

    'max_entries' => 3,

    'schema' => [
        'jenis' => ['jadwal', 'pengeluaran', 'pertanyaan', 'batal', 'ubah', 'tidak_ada'],
        'pekerjaan' => ['laptop_komputer', 'cctv', 'listrik_jaringan', 'lainnya'],
        'kategori' => ['sparepart', 'material', 'transport', 'alat', 'konsumsi', 'komunikasi', 'lain-lain'],
        'penanda_salat' => ['subuh', 'zuhur', 'ashar', 'magrib', 'isya'],
        'keterangan' => ['sebelum', 'setelah', 'sekitar'],
        'status_bayar' => ['sudah', 'belum'],
    ],

    'prompts' => [
        'system' => resource_path('prompts/parser/system.md'),
        'few_shot' => resource_path('prompts/parser/few_shot.json'),
    ],
];
