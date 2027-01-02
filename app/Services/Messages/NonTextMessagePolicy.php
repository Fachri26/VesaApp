<?php

namespace App\Services\Messages;

final class NonTextMessagePolicy
{
    public const TOLAK_MEDIA = 'tolak_media';

    public const NON_TEKS_LAIN = 'non_teks_lain';

    /**
     * Jenis pesan media yang ditolak tanpa diunduh atau disimpan (T-059).
     *
     * @var list<string>
     */
    public const MEDIA_KINDS = [
        'photo',
        'voice',
        'video',
        'audio',
        'document',
        'sticker',
        'video_note',
        'animation',
    ];

    public function isMediaKind(string $updateKind): bool
    {
        return in_array($updateKind, self::MEDIA_KINDS, true);
    }

    public function decisionFor(string $updateType, string $updateKind): ?string
    {
        if ($updateType !== 'message') {
            return null;
        }

        if ($this->isMediaKind($updateKind)) {
            return self::TOLAK_MEDIA;
        }

        return self::NON_TEKS_LAIN;
    }

    public function reasonCodeFor(string $updateType, string $updateKind): ?string
    {
        return $this->decisionFor($updateType, $updateKind) === self::TOLAK_MEDIA
            ? 'media_tidak_didukung'
            : null;
    }
}
