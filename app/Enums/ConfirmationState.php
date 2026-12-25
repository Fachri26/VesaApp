<?php

namespace App\Enums;

enum ConfirmationState: string
{
    case Menunggu = 'menunggu';
    case Dijawab = 'dijawab';
    case Kedaluwarsa = 'kedaluwarsa';
    case Dipindahkan = 'dipindahkan';
    case Ditolak = 'ditolak';
}
