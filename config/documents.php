<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Ukuran kertas PDF dokumen (satuan point, 1 mm = 2.8346 pt)
    |--------------------------------------------------------------------------
    | Invoice dan penawaran memakai A4 tegak; kwitansi memakai A5 mendatar
    | 210 x 148 mm (595 x 420 pt).
    */
    'paper' => [
        'invoice' => ['size' => 'a4', 'orientation' => 'portrait'],
        'quote' => ['size' => 'a4', 'orientation' => 'portrait'],
        'receipt' => ['size' => [0, 0, 595, 420], 'orientation' => 'portrait'],
    ],

    'margin' => [
        'invoice' => '36pt 40pt 42pt 40pt',
        'quote' => '36pt 44pt 42pt 44pt',
        'receipt' => '24pt 28pt 24pt 28pt',
    ],

    'place' => 'Jakarta',

    'disk' => 'private',

    'font_family' => 'DejaVu Sans',

    'asset_max_bytes' => 1_048_576,

    /*
    | Catatan bea meterai kwitansi (FR-DK-09): teks konstanta yang mudah
    | diubah pemilik, tanpa perhitungan atau ambang otomatis di kode.
    */
    'receipt_stamp_note' => 'Bea meterai mengikuti ketentuan yang berlaku.',
];
