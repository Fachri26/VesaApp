<?php

namespace App\Services\Messaging\Telegram;

use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\Exceptions\BotBlockedException;
use App\Services\Messaging\Exceptions\RateLimitedException;
use App\Services\Messaging\Exceptions\TelegramApiException;
use App\Services\Messaging\InlineButton;
use App\Services\Messaging\OutgoingMessage;
use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use SergiX44\Nutgram\Nutgram;
use SergiX44\Nutgram\Telegram\Exceptions\TelegramException;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardButton;
use SergiX44\Nutgram\Telegram\Types\Keyboard\InlineKeyboardMarkup;
use Throwable;

final class TelegramChannel implements ChannelInterface
{
    private ?int $lastMessageId = null;

    public function __construct(
        private readonly Nutgram $bot,
        private readonly string $token = '',
    ) {}

    public function lastMessageId(): ?int
    {
        return $this->lastMessageId;
    }

    public function sendText(OutgoingMessage $message): void
    {
        $this->lastMessageId = null;
        $sent = $this->call(fn () => $this->bot->sendMessage(
            text: (string) $message->text,
            chat_id: $message->chatId,
        ));

        $this->rememberMessageId($sent);
    }

    public function sendButtons(OutgoingMessage $message): void
    {
        $this->lastMessageId = null;
        $markup = $this->markup($message->buttons);

        $sent = $this->call(fn () => $this->bot->sendMessage(
            text: (string) $message->text,
            chat_id: $message->chatId,
            reply_markup: $markup,
        ));

        $this->rememberMessageId($sent);
    }

    public function editText(OutgoingMessage $message): void
    {
        $markup = $message->buttons === [] ? null : $this->markup($message->buttons);

        $this->call(fn () => $this->bot->editMessageText(
            text: (string) $message->text,
            chat_id: $message->chatId,
            message_id: $message->messageId,
            reply_markup: $markup,
        ));
    }

    public function answerCallback(OutgoingMessage $message): void
    {
        $this->call(fn () => $this->bot->answerCallbackQuery(
            callback_query_id: $message->callbackQueryId,
            text: $message->text,
            show_alert: $message->showAlert,
        ));
    }

    public function deleteMessage(OutgoingMessage $message): void
    {
        $this->call(fn () => $this->bot->deleteMessage(
            (int) $message->chatId,
            (int) $message->messageId,
        ));
    }

    /**
     * @param  list<list<InlineButton>>  $rows
     */
    private function markup(array $rows): InlineKeyboardMarkup
    {
        $markup = new InlineKeyboardMarkup;

        foreach ($rows as $row) {
            $buttons = [];

            foreach ($row as $button) {
                $buttons[] = new InlineKeyboardButton(
                    text: $button->text,
                    callback_data: $button->callbackData,
                );
            }

            $markup->addRow(...$buttons);
        }

        return $markup;
    }

    private function rememberMessageId(mixed $sent): void
    {
        if (is_object($sent) && isset($sent->message_id) && is_numeric($sent->message_id)) {
            $this->lastMessageId = (int) $sent->message_id;
        }
    }

    private function call(callable $action): mixed
    {
        try {
            return $action();
        } catch (TelegramException $exception) {
            $description = $this->sanitize($exception->getMessage());

            if ($exception->getCode() === 403) {
                throw new BotBlockedException($description !== '' ? $description : 'Bot diblokir atau pengguna belum memulai bot.');
            }

            if ($exception->getCode() === 429) {
                $retryAfter = (int) $exception->getParameter('retry_after', 0);

                throw new RateLimitedException($retryAfter, $description !== '' ? $description : 'Permintaan dibatasi Telegram.');
            }

            throw new TelegramApiException($description !== '' ? $description : 'Panggilan Telegram API gagal.', $exception->getCode());
        } catch (JsonException) {
            throw new TelegramApiException('Respons Telegram tidak valid.');
        } catch (GuzzleException $exception) {
            $message = $this->sanitize($exception->getMessage());

            throw new TelegramApiException($message !== '' ? $message : 'Panggilan Telegram API gagal.');
        } catch (Throwable $exception) {
            $message = $this->sanitize($exception->getMessage());

            throw new TelegramApiException($message !== '' ? $message : 'Panggilan Telegram API gagal.');
        }
    }

    private function sanitize(string $message): string
    {
        if ($this->token !== '') {
            $message = str_replace($this->token, '[REDACTED]', $message);
        }

        return (string) preg_replace('/\b\d{5,}:[A-Za-z0-9_-]{10,}\b/', '[REDACTED]', $message);
    }
}
