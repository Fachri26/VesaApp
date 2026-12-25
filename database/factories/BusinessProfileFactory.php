<?php

namespace Database\Factories;

use App\Models\BusinessProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<BusinessProfile>
 */
class BusinessProfileFactory extends Factory
{
    public function definition(): array
    {
        return [
            'id' => 1,
            'name' => 'Vesa Servis',
            'address' => 'Jl. Contoh No. 1, Jakarta',
            'bank_account' => 'Bank Contoh 1234567890',
            'logo_path' => null,
            'stamp_path' => null,
            'signature_path' => null,
            'phone' => '0210000000',
            'email' => 'usaha@contoh.test',
            'default_payment_terms' => 'Pelunasan setelah pekerjaan selesai.',
            'default_warranty' => 'Garansi 7 hari untuk jasa.',
            'default_notes' => 'Software tidak termasuk garansi.',
        ];
    }
}
