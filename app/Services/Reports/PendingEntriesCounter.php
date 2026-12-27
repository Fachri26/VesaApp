<?php

namespace App\Services\Reports;

use App\Enums\ExpenseStatus;
use App\Enums\MessageStatus;
use App\Models\Expense;
use App\Models\IncomingMessage;
use Illuminate\Support\Facades\DB;

final class PendingEntriesCounter
{
    /**
     * @var list<string>
     */
    private const CONFLICT_KINDS = ['K1', 'K2', 'K6', 'K7', 'K8', 'K9'];

    /**
     * @return array{expense_waiting: int, conflict_cases: int, failed_messages: int, total: int}
     */
    public function counts(): array
    {
        $expenseWaiting = (int) Expense::query()
            ->whereNull('deleted_at')
            ->where('status', ExpenseStatus::MenungguKonfirmasi->value)
            ->count();

        $conflictCases = (int) DB::table('conflict_cases')
            ->whereNull('chosen_option')
            ->whereIn('kind', self::CONFLICT_KINDS)
            ->count();

        $failedMessages = (int) IncomingMessage::query()
            ->where('status', MessageStatus::Gagal->value)
            ->count();

        return [
            'expense_waiting' => $expenseWaiting,
            'conflict_cases' => $conflictCases,
            'failed_messages' => $failedMessages,
            'total' => $expenseWaiting + $conflictCases + $failedMessages,
        ];
    }
}
