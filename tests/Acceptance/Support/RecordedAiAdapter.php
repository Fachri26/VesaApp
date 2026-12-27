<?php

namespace Tests\Acceptance\Support;

use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\AiParseRequest;
use App\Services\Parser\Ai\AiParseResult;
use App\Services\Parser\Ai\FakeAiParser;
use App\Services\Parser\Ai\ParseResultSchema;
use App\Services\Parser\Header\ConversationHeaderParser;
use App\Services\Parser\Header\HeaderContext;
use App\Services\Parser\Text\MaskContext;
use App\Services\Parser\Text\Masker;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Adapter AI rekaman offline untuk suite penerimaan: tidak pernah memanggil jaringan.
 */
final class RecordedAiAdapter implements AiParser
{
    public function __construct(private readonly FakeAiParser $inner) {}

    /**
     * @param  array<string, array<string, mixed>|string>  $byRawText
     * @param  list<string>  $technicians
     */
    public static function fromRawTexts(array $byRawText, array $technicians = ['Teknisi']): self
    {
        $clients = DB::table('clients')
            ->whereNull('archived_at')
            ->whereNull('merged_into_id')
            ->get(['id', 'name', 'address']);

        $knownClients = [];
        $addresses = [];

        foreach ($clients as $client) {
            $knownClients[(int) $client->id] = (string) $client->name;

            if (is_string($client->address) && trim($client->address) !== '') {
                $addresses[] = trim($client->address);
            }
        }

        $responses = [];
        $headers = app(ConversationHeaderParser::class);
        $masker = app(Masker::class);

        foreach ($byRawText as $raw => $entry) {
            $conversation = $headers->parse(
                $raw,
                new HeaderContext(CarbonImmutable::now('UTC'), $technicians),
            );
            $masked = $masker->maskForAi(
                $conversation,
                new MaskContext($knownClients, array_values(array_unique($addresses)), $technicians),
            );
            $responses[FakeAiParser::keyFor($masked)] = is_array($entry) && array_key_exists('entries', $entry)
                ? $entry
                : ['entries' => [$entry]];
        }

        return new self(new FakeAiParser(app(ParseResultSchema::class), $responses));
    }

    public function parse(AiParseRequest $request): AiParseResult
    {
        return $this->inner->parse($request);
    }
}
