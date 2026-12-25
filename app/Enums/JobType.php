<?php

namespace App\Enums;

enum JobType: string
{
    case LaptopKomputer = 'laptop_komputer';
    case Cctv = 'cctv';
    case ListrikJaringan = 'listrik_jaringan';
    case Lainnya = 'lainnya';
}
