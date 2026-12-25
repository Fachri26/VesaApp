<?php

namespace App\Services\Parser\Header;

use App\Support\Wib;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

final readonly class HeaderContext
{
    public CarbonImmutable $receivedAt;

    /** @var list<string> */
    public array $technicianNames;

    public ?string $phoneDateOrder;

    /**
     * @param  iterable<string>  $technicianNames
     */
    public function __construct(
        DateTimeInterface $receivedAt,
        iterable $technicianNames = [],
        ?string $phoneDateOrder = null,
    ) {
        $this->receivedAt = CarbonImmutable::instance($receivedAt)->setTimezone(Wib::TIMEZONE);

        $names = [];

        foreach ($technicianNames as $name) {
            $trimmed = trim((string) $name);

            if ($trimmed !== '') {
                $names[] = $trimmed;
            }
        }

        $this->technicianNames = $names;

        if ($phoneDateOrder === null) {
            $this->phoneDateOrder = null;
        } else {
            $normalized = strtolower(trim($phoneDateOrder));

            if (! in_array($normalized, ['dmy', 'mdy'], true)) {
                throw new InvalidArgumentException('phoneDateOrder harus dmy, mdy, atau null.');
            }

            $this->phoneDateOrder = $normalized;
        }
    }
}
