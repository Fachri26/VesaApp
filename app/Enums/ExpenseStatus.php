<?php

namespace App\Enums;

enum ExpenseStatus: string
{
    case SudahDibayar = 'sudah_dibayar';
    case BelumDibayar = 'belum_dibayar';
    case MenungguKonfirmasi = 'menunggu_konfirmasi';
}
