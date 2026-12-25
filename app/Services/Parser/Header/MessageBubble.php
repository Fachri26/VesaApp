<?php

namespace App\Services\Parser\Header;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final readonly class MessageBubble
{
    public const ROLE_TEKNISI = 'teknisi';

    public const ROLE_KLIEN = 'klien';

    public const ROLE_SISTEM = 'sistem';

    public const ROLE_TIDAK_DIKETAHUI = 'tidak_diketahui';

    public const ROLES = [
        self::ROLE_TEKNISI,
        self::ROLE_KLIEN,
        self::ROLE_SISTEM,
        self::ROLE_TIDAK_DIKETAHUI,
    ];

    public CarbonImmutable $sentAt;

    public function __construct(
        public int $index,
        public ?string $speakerLabel,
        public string $speakerRole,
        CarbonImmutable $sentAt,
        public string $body,
    ) {
        if (! in_array($speakerRole, self::ROLES, true)) {
            throw new InvalidArgumentException("Peran pembicara tidak dikenal: {$speakerRole}.");
        }

        $this->sentAt = $sentAt->setTimezone('UTC');
    }
}
