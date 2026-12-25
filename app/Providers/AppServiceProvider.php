<?php

namespace App\Providers;

use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\Telegram\TelegramBotFactory;
use App\Services\Messaging\Telegram\TelegramChannel;
use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\GeminiParser;
use App\Services\Telegram\Pipeline\MessagePipeline;
use App\Services\Telegram\Pipeline\NullMessagePipeline;
use App\Support\TelegramMode;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use SergiX44\Nutgram\Nutgram;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TelegramBotFactory::class);
        $this->app->singleton(Nutgram::class, fn ($app) => $app->make(TelegramBotFactory::class)->make());
        $this->app->singleton(ChannelInterface::class, fn ($app) => new TelegramChannel(
            $app->make(Nutgram::class),
            (string) config('services.telegram.bot_token'),
        ));

        $this->app->bind(MessagePipeline::class, NullMessagePipeline::class);

        $this->app->bind(AiParser::class, function ($app) {
            $provider = (string) config('ai.provider', 'gemini');

            return match ($provider) {
                'gemini' => $app->make(GeminiParser::class),
                default => throw new \InvalidArgumentException("Penyedia AI tidak dikenal: {$provider}."),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        TelegramMode::assertValid();

        RateLimiter::for('telegram-webhook', function (Request $request) {
            return Limit::perMinute((int) config('telegram.webhook.rate_limit_per_minute', 120))
                ->by($request->ip() ?: 'unknown');
        });

        RateLimiter::for('health', function (Request $request) {
            return Limit::perMinute((int) config('vesa.health.rate_limit_per_minute', 60))
                ->by($request->ip() ?: 'unknown');
        });
    }
}
