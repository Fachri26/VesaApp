<?php

namespace App\Models;

use App\Enums\ExpenseStatus;
use App\Support\Concerns\HasVersion;
use Database\Factories\ExpenseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Expense extends Model
{
    /** @use HasFactory<ExpenseFactory> */
    use HasFactory, HasVersion, SoftDeletes;

    protected $fillable = [
        'code',
        'category_id',
        'client_id',
        'schedule_id',
        'parse_result_id',
        'document_item_id',
        'amount',
        'spent_on',
        'item_name',
        'supplier',
        'notes',
        'paid_on',
        'status',
        'version',
        'deleted_at',
    ];

    protected function casts(): array
    {
        return [
            'category_id' => 'integer',
            'client_id' => 'integer',
            'schedule_id' => 'integer',
            'parse_result_id' => 'integer',
            'document_item_id' => 'integer',
            'amount' => 'integer',
            'spent_on' => 'date',
            'paid_on' => 'date',
            'status' => ExpenseStatus::class,
            'version' => 'integer',
            'deleted_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $expense): void {
            if ($expense->code === null || $expense->code === '') {
                $value = DB::selectOne("SELECT nextval('expense_code_seq') AS value")->value;
                $expense->code = 'P-'.$value;
            }

            $status = $expense->status instanceof ExpenseStatus
                ? $expense->status
                : ExpenseStatus::tryFrom((string) ($expense->status ?? '')) ?? ExpenseStatus::SudahDibayar;

            $expense->status = $status;

            if (in_array($status, [ExpenseStatus::BelumDibayar, ExpenseStatus::MenungguKonfirmasi], true)) {
                $expense->paid_on = null;
            } elseif ($expense->paid_on === null) {
                $expense->paid_on = $expense->spent_on;
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(Schedule::class);
    }

    public function parseResult(): BelongsTo
    {
        return $this->belongsTo(ParseResult::class);
    }

    public function documentItem(): BelongsTo
    {
        return $this->belongsTo(DocumentItem::class);
    }
}
