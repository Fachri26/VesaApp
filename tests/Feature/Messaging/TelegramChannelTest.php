<?php

namespace Tests\Feature\Messaging;

use App\Services\Messaging\Exceptions\BotBlockedException;
use App\Services\Messaging\Exceptions\RateLimitedException;
use App\Services\Messaging\Exceptions\TelegramApiException;
use App\Services\Messaging\InlineButton;
use App\Services\Messaging\OutgoingMessage;
use App\Services\Messaging\Telegram\TelegramChannel;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use SergiX44\Nutgram\Configuration;
use SergiX44\Nutgram\Nutgram;
use Tests\TestCase;

class TelegramChannelTest extends TestCase
{
    private const TOKEN = '123456:TEST-TOKEN-NOT-REAL';

    public function test_send_text_uses_plain_text_without_parse_mode(): void
    {
        [$channel, $mock] = $this->channel([
            $this->messageResponse(),
        ]);

        $channel->sendText(OutgoingMessage::text(1001, '<b>Halo</b> & <script>tanpa markup</script>'));

        $request = $mock->getLastRequest();
        $this->assertNotNull($request);
        $this->assertStringEndsWith('/sendMessage', (string) $request->getUri());

        $payload = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1001, $payload['chat_id']);
        $this->assertSame('<b>Halo</b> & <script>tanpa markup</script>', $payload['text']);
        $this->assertArrayNotHasKey('parse_mode', $payload);
    }

    public function test_send_buttons_sends_inline_keyboard_with_callback_data_within_64_bytes(): void
    {
        [$channel, $mock] = $this->channel([
            $this->messageResponse(),
        ]);

        $buttons = [
            [
                new InlineButton('Ya', 'c:12:ya:A'),
                new InlineButton('Ubah', 'j:5:ubah:2'),
            ],
            [
                new InlineButton('Batal', 'p:7:batal:1'),
            ],
        ];

        $channel->sendButtons(OutgoingMessage::buttons(1001, 'Konfirmasi?', $buttons));

        $request = $mock->getLastRequest();
        $this->assertNotNull($request);
        $this->assertStringEndsWith('/sendMessage', (string) $request->getUri());

        $payload = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertArrayNotHasKey('parse_mode', $payload);
        $this->assertSame('Konfirmasi?', $payload['text']);
        $this->assertSame([
            [
                ['text' => 'Ya', 'callback_data' => 'c:12:ya:A'],
                ['text' => 'Ubah', 'callback_data' => 'j:5:ubah:2'],
            ],
            [
                ['text' => 'Batal', 'callback_data' => 'p:7:batal:1'],
            ],
        ], $payload['reply_markup']['inline_keyboard']);

        foreach ($payload['reply_markup']['inline_keyboard'] as $row) {
            foreach ($row as $button) {
                $this->assertLessThanOrEqual(64, strlen($button['callback_data']));
            }
        }
    }

    public function test_callback_data_over_64_bytes_or_wrong_prefix_is_rejected_before_http(): void
    {
        $mock = new MockHandler([]);
        $handler = HandlerStack::create($mock);
        $bot = new Nutgram(self::TOKEN, new Configuration(clientOptions: ['handler' => $handler]));
        $channel = new TelegramChannel($bot, self::TOKEN);

        try {
            $channel->sendButtons(OutgoingMessage::buttons(1001, 'Konfirmasi?', [
                [new InlineButton('Ya', 'c:12:ya:'.str_repeat('a', 57))],
            ]));
            $this->fail('callback_data lebih dari 64 byte seharusnya ditolak.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('64 byte', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        new InlineButton('Nama', 'nama klien rahasia');
    }

    public function test_edit_answer_callback_and_delete_map_to_expected_payloads(): void
    {
        [$channel, $mock] = $this->channel([
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => true])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => true])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode(['ok' => true, 'result' => true])),
        ]);

        $channel->editText(OutgoingMessage::edit(1001, 77, 'Teks baru', [
            [new InlineButton('Selesai', 'j:5:selesai:2')],
        ]));

        $editRequest = $mock->getLastRequest();
        $this->assertNotNull($editRequest);
        $this->assertStringEndsWith('/editMessageText', (string) $editRequest->getUri());
        $editBody = (string) $editRequest->getBody();
        $this->assertStringContainsString('name="text"', $editBody);
        $this->assertStringContainsString('Teks baru', $editBody);
        $this->assertStringContainsString('name="message_id"', $editBody);
        $this->assertStringContainsString('name="reply_markup"', $editBody);
        $this->assertStringContainsString('j:5:selesai:2', $editBody);
        $this->assertStringNotContainsString('name="parse_mode"', $editBody);

        $channel->answerCallback(OutgoingMessage::callback('cbq-1', 'Tersimpan', true));

        $callbackRequest = $mock->getLastRequest();
        $this->assertNotNull($callbackRequest);
        $this->assertStringEndsWith('/answerCallbackQuery', (string) $callbackRequest->getUri());
        $callbackPayload = json_decode((string) $callbackRequest->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('cbq-1', $callbackPayload['callback_query_id']);
        $this->assertSame('Tersimpan', $callbackPayload['text']);
        $this->assertTrue($callbackPayload['show_alert']);

        $channel->deleteMessage(OutgoingMessage::delete(1001, 77));

        $deleteRequest = $mock->getLastRequest();
        $this->assertNotNull($deleteRequest);
        $this->assertStringEndsWith('/deleteMessage', (string) $deleteRequest->getUri());
        $deletePayload = json_decode((string) $deleteRequest->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1001, $deletePayload['chat_id']);
        $this->assertSame(77, $deletePayload['message_id']);
    }

    public function test_403_maps_to_bot_blocked_exception_without_token_leak(): void
    {
        [$channel] = $this->channel([
            $this->errorResponse(403, 'Forbidden: bot was blocked by the user'),
        ]);

        try {
            $channel->sendText(OutgoingMessage::text(1001, 'Halo'));
            $this->fail('403 seharusnya menjadi BotBlockedException.');
        } catch (BotBlockedException $exception) {
            $this->assertStringContainsString('blocked', $exception->getMessage());
            $this->assertStringNotContainsString(self::TOKEN, $exception->getMessage());
            $this->assertStringNotContainsString(self::TOKEN, $exception->getTraceAsString());
            $this->assertStringNotContainsString(self::TOKEN, (string) $exception);
        }
    }

    public function test_429_maps_to_rate_limited_exception_with_retry_after(): void
    {
        [$channel] = $this->channel([
            $this->errorResponse(429, 'Too Many Requests: retry after 17', ['retry_after' => 17]),
        ]);

        try {
            $channel->sendText(OutgoingMessage::text(1001, 'Halo'));
            $this->fail('429 seharusnya menjadi RateLimitedException.');
        } catch (RateLimitedException $exception) {
            $this->assertSame(17, $exception->retryAfter);
            $this->assertStringNotContainsString(self::TOKEN, (string) $exception);
        }
    }

    public function test_other_api_error_maps_to_telegram_api_exception_and_redacts_token(): void
    {
        [$channel] = $this->channel([
            $this->errorResponse(400, 'Bad Request: token '.self::TOKEN.' tidak valid'),
        ]);

        try {
            $channel->sendText(OutgoingMessage::text(1001, 'Halo'));
            $this->fail('400 seharusnya menjadi TelegramApiException.');
        } catch (TelegramApiException $exception) {
            $this->assertSame(400, $exception->telegramCode);
            $this->assertStringNotContainsString(self::TOKEN, $exception->getMessage());
            $this->assertStringNotContainsString(self::TOKEN, $exception->getTraceAsString());
            $this->assertStringNotContainsString(self::TOKEN, (string) $exception);
            $this->assertStringContainsString('[REDACTED]', $exception->getMessage());
        }
    }

    public function test_network_failure_maps_to_telegram_api_exception_without_token(): void
    {
        [$channel] = $this->channel([
            new ConnectException(
                'cURL error 28: Connection timed out for https://api.telegram.org/bot'.self::TOKEN.'/sendMessage',
                new Request('POST', 'https://api.telegram.org/bot'.self::TOKEN.'/sendMessage'),
            ),
        ]);

        try {
            $channel->sendText(OutgoingMessage::text(1001, 'Halo'));
            $this->fail('Gagal koneksi seharusnya menjadi TelegramApiException.');
        } catch (TelegramApiException $exception) {
            $this->assertStringNotContainsString(self::TOKEN, $exception->getMessage());
            $this->assertStringNotContainsString(self::TOKEN, (string) $exception);
            $this->assertMatchesRegularExpression('/\*\*\*\*\*|\[REDACTED\]/', $exception->getMessage());
        }
    }

    /**
     * @param  list<mixed>  $responses
     * @return array{0: TelegramChannel, 1: MockHandler}
     */
    private function channel(array $responses): array
    {
        $mock = new MockHandler($responses);
        $handler = HandlerStack::create($mock);
        $bot = new Nutgram(self::TOKEN, new Configuration(clientOptions: ['handler' => $handler]));

        return [new TelegramChannel($bot, self::TOKEN), $mock];
    }

    private function messageResponse(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'ok' => true,
            'result' => [
                'message_id' => 10,
                'date' => 1_797_000_000,
                'chat' => ['id' => 1001, 'type' => 'private'],
            ],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function errorResponse(int $code, string $description, array $parameters = []): Response
    {
        $body = [
            'ok' => false,
            'error_code' => $code,
            'description' => $description,
        ];

        if ($parameters !== []) {
            $body['parameters'] = $parameters;
        }

        return new Response($code, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
