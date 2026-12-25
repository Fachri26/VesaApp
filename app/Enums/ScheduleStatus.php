<?php

namespace App\Enums;

enum ScheduleStatus: string
{
    case Terjadwal = 'terjadwal';
    case Tentatif = 'tentatif';
    case MenungguKonfirmasi = 'menunggu_konfirmasi';
    case Selesai = 'selesai';
    case Dibatalkan = 'dibatalkan';
    case BelumSepakat = 'belum_sepakat';
}
