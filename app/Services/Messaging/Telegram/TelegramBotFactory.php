<?php

namespace App\Services\Messaging\Telegram;

use App\Services\Messaging\Exceptions\MessagingException;
use SergiX44\Nutgram\Configuration;
use SergiX44\Nutgram\Nutgram;

class TelegramBotFactory
{
    public function make(): Nutgram
    {
        $token = trim((string) config('services.telegram.bot_token'));

        if ($token === '') {
            throw new MessagingException('Token bot Telegram belum dikonfigurasi.');
        }

        return new Nutgram($token, new Configuration(
            clientTimeout: (int) config('telegram.client_timeout', 10),
            pollingTimeout: (int) config('telegram.polling.timeout', 25),
            pollingLimit: (int) config('telegram.polling.limit', 100),
        ));
    }
}
