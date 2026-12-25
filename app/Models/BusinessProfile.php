<?php

namespace App\Models;

use Database\Factories\BusinessProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BusinessProfile extends Model
{
    /** @use HasFactory<BusinessProfileFactory> */
    use HasFactory;

    protected $table = 'business_profile';

    protected $fillable = [
        'id',
        'name',
        'address',
        'bank_account',
        'logo_path',
        'stamp_path',
        'signature_path',
        'phone',
        'email',
        'default_payment_terms',
        'default_warranty',
        'default_notes',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
