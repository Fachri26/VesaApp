<?php

namespace App\Support\Concerns;

trait HasVersion
{
    public function entryType(): string
    {
        return strtolower(class_basename($this));
    }

    public function versionNumber(): int
    {
        return (int) $this->getAttribute('version');
    }
}
