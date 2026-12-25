<?php

namespace App\Enums;

enum MessageStatus: string
{
    case Menunggu = 'menunggu';
    case Diproses = 'diproses';
    case Selesai = 'selesai';
    case Gagal = 'gagal';
    case Dilewati = 'dilewati';
}
