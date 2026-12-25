<?php

namespace App\Models;

use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    protected $fillable = [
        'invoice_id',
        'reversal_of_id',
        'paid_on',
        'amount',
        'method',
        'category',
        'notes',
        'is_overpayment',
    ];

    protected function casts(): array
    {
        return [
            'invoice_id' => 'integer',
            'reversal_of_id' => 'integer',
            'paid_on' => 'date',
            'amount' => 'integer',
            'is_overpayment' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Document::class, 'invoice_id');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    public function receiptPayments(): HasMany
    {
        return $this->hasMany(ReceiptPayment::class, 'payment_id');
    }
}
