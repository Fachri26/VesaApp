<?php

namespace App\Services\Conflicts;

use App\Enums\ConflictKind;

class ConflictRegistry
{
    /**
     * @var array<string, ConflictHandler>
     */
    private array $handlers = [];

    public function register(ConflictHandler $handler): void
    {
        $this->handlers[$handler->kind()] = $handler;
    }

    public function forKind(ConflictKind|string $kind): ?ConflictHandler
    {
        $key = $kind instanceof ConflictKind ? $kind->value : $kind;

        return $this->handlers[$key] ?? null;
    }

    public function hasHandler(ConflictKind|string $kind): bool
    {
        return $this->forKind($kind) !== null;
    }

    /**
     * @return array<string, string>
     */
    public function options(ConflictKind|string $kind): array
    {
        $handler = $this->forKind($kind);

        return $handler === null ? [] : $handler->options();
    }
}
