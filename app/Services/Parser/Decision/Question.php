<?php

namespace App\Services\Parser\Decision;

final readonly class Question
{
    /**
     * @param  list<array{text: string, callback_data: string}>  $buttons
     */
    public function __construct(
        public string $field,
        public string $text,
        public array $buttons,
        public int $priority = 4,
    ) {}

    /**
     * @return array{field: string, text: string, buttons: list<array{text: string, callback_data: string}>, priority: int}
     */
    public function toArray(): array
    {
        return [
            'field' => $this->field,
            'text' => $this->text,
            'buttons' => $this->buttons,
            'priority' => $this->priority,
        ];
    }
}
