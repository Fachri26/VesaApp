<?php

namespace App\Providers;

use App\Models\AccessToken;
use App\Models\BusinessProfile;
use App\Models\Document;
use App\Models\Payment;
use App\Models\Setting;
use App\Models\Unit;
use App\Policies\BusinessProfilePolicy;
use App\Policies\CashReportPolicy;
use App\Policies\DashboardPolicy;
use App\Policies\DataExportPolicy;
use App\Policies\DocumentPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\PortalPolicy;
use App\Policies\ReceiptPolicy;
use App\Policies\ReceivablePolicy;
use App\Policies\ReplayPolicy;
use App\Policies\ReviewPolicy;
use App\Policies\SettingsPolicy;
use App\Policies\UnitPolicy;
use App\Services\Conflicts\ConflictRegistry;
use App\Services\Conflicts\Handlers\K11Handler;
use App\Services\Conflicts\Handlers\K1Handler;
use App\Services\Conflicts\Handlers\K2Handler;
use App\Services\Conflicts\Handlers\K5Handler;
use App\Services\Conflicts\Handlers\K6Handler;
use App\Services\Conflicts\Handlers\K7Handler;
use App\Services\Conflicts\Handlers\K8Handler;
use App\Services\Conflicts\Handlers\K9Handler;
use App\Services\Documents\Pdf\DocumentPdfRenderer;
use App\Services\Documents\Pdf\DompdfRenderer;
use App\Services\Messaging\ChannelInterface;
use App\Services\Messaging\Telegram\TelegramBotFactory;
use App\Services\Messaging\Telegram\TelegramChannel;
use App\Services\Parser\Ai\AiParser;
use App\Services\Parser\Ai\GeminiParser;
use App\Services\Telegram\Pipeline\EntryMessagePipeline;
use App\Services\Telegram\Pipeline\MessagePipeline;
use App\Support\TelegramMode;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use SergiX44\Nutgram\Nutgram;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ConflictRegistry::class);
        $this->app->singleton(TelegramBotFactory::class);
        $this->app->singleton(Nutgram::class, fn ($app) => $app->make(TelegramBotFactory::class)->make());
        $this->app->singleton(ChannelInterface::class, fn ($app) => new TelegramChannel(
            $app->make(Nutgram::class),
            (string) config('services.telegram.bot_token'),
        ));

        $this->app->bind(MessagePipeline::class, EntryMessagePipeline::class);
        $this->app->bind(DocumentPdfRenderer::class, DompdfRenderer::class);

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

        Gate::policy(Setting::class, SettingsPolicy::class);
        Gate::policy(BusinessProfile::class, BusinessProfilePolicy::class);
        Gate::policy(Document::class, DocumentPolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy('receipt', ReceiptPolicy::class);
        Gate::policy(ReplayPolicy::class, ReplayPolicy::class);
        Gate::policy(ReviewPolicy::class, ReviewPolicy::class);
        Gate::policy(CashReportPolicy::class, CashReportPolicy::class);
        Gate::policy(DataExportPolicy::class, DataExportPolicy::class);
        Gate::policy(ReceivablePolicy::class, ReceivablePolicy::class);
        Gate::policy(DashboardPolicy::class, DashboardPolicy::class);
        Gate::policy(Unit::class, UnitPolicy::class);
        Gate::policy(UnitPolicy::class, UnitPolicy::class);
        Gate::policy(AccessToken::class, PortalPolicy::class);

        $this->app->make(ConflictRegistry::class)->register($this->app->make(K1Handler::class));
        $this->app->make(ConflictRegistry::class)->register($this->app->make(K2Handler::class));
        $this->app->make(ConflictRegistry::class)->register($this->app->make(K5Handler::class));
        $this->app->make(ConflictRegistry::class)->register($this->app->make(K11Handler::class));
        $this->app->make(ConflictRegistry::class)->register($this->app->make(K6Handler::class));
        $this->app->make(ConflictRegistry::class)->register($this->app->make(K7Handler::class));
        $this->app->make(ConflictRegistry::class)->register($this->app->make(K8Handler::class));
        $this->app->make(ConflictRegistry::class)->register($this->app->make(K9Handler::class));

        RateLimiter::for('telegram-webhook', function (Request $request) {
            return Limit::perMinute((int) config('telegram.webhook.rate_limit_per_minute', 120))
                ->by($request->ip() ?: 'unknown');
        });

        RateLimiter::for('health', function (Request $request) {
            return Limit::perMinute((int) config('vesa.health.rate_limit_per_minute', 60))
                ->by($request->ip() ?: 'unknown');
        });

        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinute((int) config('auth.rate_limits.login_per_minute', 10))
                ->by('login:'.($request->ip() ?: 'unknown'));
        });

        RateLimiter::for('oauth-callback', function (Request $request) {
            return Limit::perMinute((int) config('auth.rate_limits.callback_per_minute', 10))
                ->by('oauth-callback:'.($request->ip() ?: 'unknown'));
        });

        foreach (['finalize' => 10, 'export' => 5, 'replay' => 10, 'upload' => 20, 'payment' => 20] as $name => $perMinute) {
            RateLimiter::for($name, function (Request $request) use ($name, $perMinute) {
                $actor = $request->user()?->getAuthIdentifier() ?: ($request->ip() ?: 'unknown');

                return Limit::perMinute($perMinute)->by($name.':'.$actor);
            });
        }

        RateLimiter::for('portal', function (Request $request) {
            $token = (string) (
                $request->route('token')
                ?? $request->query('access_token_id')
                ?? $request->bearerToken()
                ?? ''
            );

            return Limit::perMinute(30)
                ->by('portal:'.($request->ip() ?: 'unknown').':'.hash('sha256', $token));
        });

        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }
    }
}
