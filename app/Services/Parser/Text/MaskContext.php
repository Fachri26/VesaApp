<?php

namespace App\Services\Parser\Text;

final class MaskContext
{
    /** @var array<string, string> token => nilai asli (hanya di memori) */
    public array $placeholders = [];

    /**
     * @param  array<int|string, string>  $knownClients  id/nama klien => nama
     * @param  list<string>  $addresses
     * @param  list<string>  $technicianNames
     */
    public function __construct(
        public array $knownClients = [],
        public array $addresses = [],
        public array $technicianNames = [],
    ) {}

    public function remember(string $token, string $original): void
    {
        if (! array_key_exists($token, $this->placeholders)) {
            $this->placeholders[$token] = $original;
        }
    }

    public function original(string $token): ?string
    {
        return $this->placeholders[$token] ?? null;
    }

    /**
     * @return array<int|string, string>
     */
    public function knownClientNames(): array
    {
        $names = [];

        foreach ($this->knownClients as $key => $name) {
            if (is_string($name) && trim($name) !== '') {
                $names[$key] = trim($name);
            }
        }

        return $names;
    }
}
