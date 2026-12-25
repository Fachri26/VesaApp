<?php

namespace App\Services\Bot\Handlers;

use App\Models\IncomingMessage;

final class HelpHandler
{
    public const TEXT = <<<'TEXT'
Perintah yang tersedia:
/jadwal - lihat jadwal hari ini (WIB)
/besok - lihat jadwal besok (WIB)
/bantuan - tampilkan bantuan ini
batal J-12 - batalkan jadwal
ubah J-12 lokasi Jl. Melati No. 9 - ubah satu field jadwal
selesai J-12 - tandai jadwal selesai
Balas pesan jadwal dengan batal, ubah, atau selesai untuk menunjuk jadwal pada pesan itu.
TEXT;

    /**
     * @return array{text: string, buttons?: list<list<array{text: string, callback_data: string}>>}
     */
    public function handle(IncomingMessage $message): array
    {
        return ['text' => self::TEXT];
    }
}
