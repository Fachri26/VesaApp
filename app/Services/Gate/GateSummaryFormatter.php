<?php

namespace App\Services\Gate;

use App\Services\Parser\Header\ParsedConversation;
use App\Support\Wib;

final class GateSummaryFormatter
{
    public function format(ParsedConversation $conversation): string
    {
        $lines = [];
        $lines[] = 'Mode gate: '.count($conversation->bubbles).' gelembung terbaca.';

        if (! $conversation->hasHeader) {
            $lines[] = 'Header tidak terdeteksi; pembicara dianggap tidak diketahui.';
        }

        if ($conversation->ambiguities !== []) {
            $lines[] = 'Peringatan: '.implode(', ', $conversation->ambiguities);
        }

        foreach ($conversation->bubbles as $bubble) {
            $wib = Wib::fromUtc($bubble->sentAt)->format('Y-m-d H:i');
            $label = $bubble->speakerLabel ?? '-';
            $lines[] = sprintf(
                '%d. %s | %s | %s | %s',
                $bubble->index + 1,
                $wib.' WIB',
                $bubble->speakerRole,
                $label,
                $this->singleLine($bubble->body),
            );
        }

        return implode("\n", $lines);
    }

    private function singleLine(string $text): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);

        if (mb_strlen($collapsed, 'UTF-8') > 160) {
            return mb_substr($collapsed, 0, 157, 'UTF-8').'...';
        }

        return $collapsed;
    }
}
