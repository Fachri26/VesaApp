<?php

namespace App\Enums;

enum OutboundStatus: string
{
    case Menunggu = 'menunggu';
    case Terkirim = 'terkirim';
    case Gagal = 'gagal';
}
