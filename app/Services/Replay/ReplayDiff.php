<?php

namespace App\Services\Replay;

use ArrayAccess;
use ArrayIterator;
use Countable;
use IteratorAggregate;
use JsonSerializable;
use Traversable;

/**
 * Diff tampilan per kolom antara snapshot lama dan hasil proses ulang.
 *
 * @implements ArrayAccess<string, array{label: string, old: string, new: string}>
 * @implements IteratorAggregate<string, array{label: string, old: string, new: string}>
 */
final class ReplayDiff implements ArrayAccess, Countable, IteratorAggregate, JsonSerializable
{
    /**
     * @param  array<string, array{label: string, old: string, new: string}>  $changes
     */
    public function __construct(
        private readonly array $changes = [],
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $changes = [];

        foreach ($data as $column => $change) {
            if (! is_string($column) || ! is_array($change)) {
                continue;
            }

            $changes[$column] = [
                'label' => (string) ($change['label'] ?? $column),
                'old' => (string) ($change['old'] ?? ''),
                'new' => (string) ($change['new'] ?? ''),
            ];
        }

        return new self($changes);
    }

    /**
     * @return array<string, array{label: string, old: string, new: string}>
     */
    public function all(): array
    {
        return $this->changes;
    }

    /**
     * @return array<string, array{label: string, old: string, new: string}>
     */
    public function toArray(): array
    {
        return $this->changes;
    }

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    /**
     * @return list<string>
     */
    public function changedColumns(): array
    {
        return array_keys($this->changes);
    }

    /**
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [];

        foreach ($this->changes as $change) {
            $lines[] = "{$change['label']}: {$change['old']} → {$change['new']}";
        }

        return $lines;
    }

    public function count(): int
    {
        return count($this->changes);
    }

    public function jsonSerialize(): array
    {
        return $this->changes;
    }

    public function offsetExists(mixed $offset): bool
    {
        return is_string($offset) && array_key_exists($offset, $this->changes);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return is_string($offset) ? ($this->changes[$offset] ?? null) : null;
    }

    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \LogicException('ReplayDiff bersifat read-only.');
    }

    public function offsetUnset(mixed $offset): void
    {
        throw new \LogicException('ReplayDiff bersifat read-only.');
    }

    public function getIterator(): Traversable
    {
        return new ArrayIterator($this->changes);
    }
}
