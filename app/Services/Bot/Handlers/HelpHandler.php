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
unit U-1 - lihat ringkasan unit
unit U-1 dikerjakan - ubah status unit
unit U-1 kurang charger - tambah barang kurang
unit U-1 lebih tas - tambah barang lebih
unit U-1 catatan teks - tambah catatan internal unit
unit U-1 disetujui 350000 via whatsapp - catat persetujuan biaya unit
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
