<?php

namespace Tests\Feature\Messaging;

use App\Http\Controllers\Telegram\StartController;
use App\Models\TelegramUser;
use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\OutgoingMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StartControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_start_from_registered_user_fills_profile_and_replies_with_command_list(): void
    {
        TelegramUser::create([
            'telegram_id' => 1001,
            'chat_name' => null,
            'started_at' => null,
            'revoked_at' => null,
        ]);

        $channel = $this->fakeChannel();
        $handled = app(StartController::class)->handle($this->message('/start', 1001), $channel);

        $this->assertTrue($handled);

        $user = TelegramUser::query()->findOrFail(1001);
        $this->assertSame('Budi Santoso', $user->chat_name);
        $this->assertNotNull($user->started_at);

        $this->assertCount(1, $channel->sent);
        $sent = $channel->sent[0];
        $this->assertSame(1001, $sent->chatId);
        foreach (['/start', '/jadwal', '/besok', '/bantuan', 'batal', 'ubah', 'selesai'] as $command) {
            $this->assertStringContainsString($command, (string) $sent->text);
        }
    }

    public function test_start_keeps_existing_chat_name_and_only_fills_started_at(): void
    {
        TelegramUser::create([
            'telegram_id' => 1002,
            'chat_name' => 'Nama Lama',
            'started_at' => null,
            'revoked_at' => null,
        ]);

        $channel = $this->fakeChannel();
        $handled = app(StartController::class)->handle($this->message('/start@VesaBot', 1002, ['first_name' => 'Nama', 'last_name' => 'Baru']), $channel);

        $this->assertTrue($handled);
        $user = TelegramUser::query()->findOrFail(1002);
        $this->assertSame('Nama Lama', $user->chat_name);
        $this->assertNotNull($user->started_at);
        $this->assertCount(1, $channel->sent);
    }

    public function test_start_from_unregistered_or_revoked_user_is_not_answered(): void
    {
        TelegramUser::create([
            'telegram_id' => 1003,
            'chat_name' => 'Dicabut',
            'started_at' => null,
            'revoked_at' => now('UTC'),
        ]);

        $channel = $this->fakeChannel();
        $controller = app(StartController::class);

        $this->assertFalse($controller->handle($this->message('/start', 9999), $channel));
        $this->assertFalse($controller->handle($this->message('/start', 1003), $channel));
        $this->assertCount(0, $channel->sent);
        $this->assertDatabaseMissing('telegram_users', ['telegram_id' => 9999]);
    }

    public function test_non_start_text_is_ignored(): void
    {
        TelegramUser::create([
            'telegram_id' => 1004,
            'chat_name' => 'Budi',
            'started_at' => null,
            'revoked_at' => null,
        ]);

        $channel = $this->fakeChannel();
        $handled = app(StartController::class)->handle($this->message('halo bot', 1004), $channel);

        $this->assertFalse($handled);
        $this->assertCount(0, $channel->sent);
        $this->assertNull(TelegramUser::query()->findOrFail(1004)->started_at);
    }

    /**
     * @param  array<string, mixed>  $from
     * @return array<string, mixed>
     */
    private function message(string $text, int $telegramId, array $from = []): array
    {
        return [
            'message_id' => 1,
            'text' => $text,
            'from' => array_merge([
                'id' => $telegramId,
                'first_name' => 'Budi',
                'last_name' => 'Santoso',
            ], $from),
            'chat' => ['id' => $telegramId, 'type' => 'private'],
        ];
    }

    private function fakeChannel(): object
    {
        return new class implements ChannelInterface
        {
            /** @var list<OutgoingMessage> */
            public array $sent = [];

            public function sendText(OutgoingMessage $message): void
            {
                $this->sent[] = $message;
            }

            public function sendButtons(OutgoingMessage $message): void
            {
                $this->sent[] = $message;
            }

            public function editText(OutgoingMessage $message): void
            {
                $this->sent[] = $message;
            }

            public function answerCallback(OutgoingMessage $message): void
            {
                $this->sent[] = $message;
            }

            public function deleteMessage(OutgoingMessage $message): void
            {
                $this->sent[] = $message;
            }
        };
    }
}
