<?php

namespace App\Services\Parser\Money;

use App\Services\Settings\Settings;

final class NominalPolicy
{
    public function __construct(
        private readonly ?int $confirmBelow = null,
        private readonly ?int $confirmAbove = null,
    ) {}

    public function confirmBelow(): int
    {
        return $this->confirmBelow ?? (int) Settings::get('nominal.confirm_below');
    }

    public function confirmAbove(): int
    {
        return $this->confirmAbove ?? (int) Settings::get('nominal.confirm_above');
    }

    /**
     * @return list<string>
     */
    public function reasonsFor(int $amount): array
    {
        $reasons = [];

        if ($amount < $this->confirmBelow()) {
            $reasons[] = 'di_bawah_ambang';
        }

        if ($amount > $this->confirmAbove()) {
            $reasons[] = 'di_atas_ambang';
        }

        return $reasons;
    }
}
