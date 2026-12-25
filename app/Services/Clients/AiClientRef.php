<?php

namespace App\Services\Clients;

final readonly class AiClientRef
{
    public function __construct(
        public ?string $placeholder = null,
        public ?string $namaMentah = null,
        public ?string $phone = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $placeholder = $data['placeholder'] ?? null;
        $namaMentah = $data['nama_mentah'] ?? null;
        $phone = $data['phone'] ?? null;

        return new self(
            is_string($placeholder) ? $placeholder : null,
            is_string($namaMentah) ? $namaMentah : null,
            is_string($phone) ? $phone : null,
        );
    }
}
