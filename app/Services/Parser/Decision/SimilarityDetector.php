<?php

namespace App\Services\Parser\Decision;

use App\Services\Parser\Time\ConversationContext;

interface SimilarityDetector
{
    /**
     * @param  array<string, mixed>  $entryDraft
     * @param  array<string, mixed>  $entry
     */
    public function detect(array $entryDraft, array $entry, ConversationContext $ctx): ?ConflictDetection;
}
