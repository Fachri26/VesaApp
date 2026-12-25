<?php

namespace App\Services\Parser\Ai;

interface AiParser
{
    /**
     * @throws AiUnavailableException
     * @throws AiInvalidOutputException
     */
    public function parse(AiParseRequest $request): AiParseResult;
}
