<?php

namespace App\Services\Clients;

final readonly class MergeResult
{
    /**
     * @param  array{id: int, name: string}  $primary
     * @param  array{id: int, name: string}  $duplicate
     * @param  array{schedules: list<int>, expenses: list<int>, documents: list<int>, contacts: list<int>}  $moved
     * @param  array{expenses: list<int>, documents: list<int>}  $held
     * @param  array{schedules: int, expenses: int, documents: int, contacts: int}  $counts
     */
    public function __construct(
        public array $primary,
        public array $duplicate,
        public array $moved,
        public array $held,
        public array $counts,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'primary' => $this->primary,
            'duplicate' => $this->duplicate,
            'moved' => $this->moved,
            'held' => $this->held,
            'counts' => $this->counts,
        ];
    }
}
