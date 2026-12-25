<?php

namespace App\Models;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Support\Concerns\HasVersion;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory, HasVersion;

    protected $fillable = [
        'type',
        'number',
        'client_id',
        'contact_id',
        'schedule_id',
        'source_quote_id',
        'subject',
        'job_location',
        'issued_on',
        'due_on',
        'discount',
        'tax_percent',
        'total',
        'status',
        'version',
        'work_completed_on',
        'valid_until',
        'estimated_days',
        'payment_terms',
        'warranty',
        'notes',
        'unlocked_at',
        'unlocked_by',
    ];

    protected function casts(): array
    {
        return [
            'client_id' => 'integer',
            'contact_id' => 'integer',
            'schedule_id' => 'integer',
            'source_quote_id' => 'integer',
            'type' => DocumentType::class,
            'status' => DocumentStatus::class,
            'issued_on' => 'date',
            'due_on' => 'date',
            'discount' => 'integer',
            'tax_percent' => 'float',
            'total' => 'integer',
            'version' => 'integer',
            'work_completed_on' => 'date',
            'valid_until' => 'date',
            'unlocked_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }

    public function sourceQuote(): BelongsTo
    {
        return $this->belongsTo(self::class, 'source_quote_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(DocumentItem::class);
    }

    public function snapshots(): HasMany
    {
        return $this->hasMany(DocumentSnapshot::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'invoice_id');
    }

    public function receiptDetail(): HasOne
    {
        return $this->hasOne(ReceiptDetail::class, 'document_id');
    }

    public function receiptPayments(): HasMany
    {
        return $this->hasMany(ReceiptPayment::class, 'receipt_id');
    }
}
