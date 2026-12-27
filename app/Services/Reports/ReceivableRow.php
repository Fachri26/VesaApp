<?php

namespace App\Services\Reports;

final class ReceivableRow
{
    public function __construct(
        public readonly int $documentId,
        public readonly ?string $number,
        public readonly ?string $clientName,
        public readonly ?string $subject,
        public readonly ?string $issuedOn,
        public readonly ?string $dueOn,
        public readonly int $total,
        public readonly int $paid,
        public readonly int $remaining,
        public readonly int $credit,
        public readonly int $ageDays,
        public readonly string $bucket,
        public readonly int $daysOverdue,
        public readonly string $status,
    ) {}

    /**
     * DTO untuk Inertia: semua nominal dikirim sebagai string digit.
     *
     * @return array{
     *     document_id: int,
     *     number: ?string,
     *     client_name: ?string,
     *     subject: ?string,
     *     issued_on: ?string,
     *     due_on: ?string,
     *     total: string,
     *     paid: string,
     *     remaining: string,
     *     credit: string,
     *     age_days: int,
     *     bucket: string,
     *     days_overdue: int,
     *     status: string
     * }
     */
    public function toArray(): array
    {
        return [
            'document_id' => $this->documentId,
            'number' => $this->number,
            'client_name' => $this->clientName,
            'subject' => $this->subject,
            'issued_on' => $this->issuedOn,
            'due_on' => $this->dueOn,
            'total' => (string) $this->total,
            'paid' => (string) $this->paid,
            'remaining' => (string) $this->remaining,
            'credit' => (string) $this->credit,
            'age_days' => $this->ageDays,
            'bucket' => $this->bucket,
            'days_overdue' => $this->daysOverdue,
            'status' => $this->status,
        ];
    }
}
