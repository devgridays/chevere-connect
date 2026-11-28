<?php

namespace App\Providers;

use App\Channels\Outbound\MessageSender;
use App\Channels\WhatsApp\WhatsAppCloudSender;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Provider adapter for sending; replaceable without touching conversation code.
        $this->app->bind(MessageSender::class, WhatsAppCloudSender::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Per API client (falls back to IP before authentication).
        RateLimiter::for('connect-api', fn (Request $request) => Limit::perMinute(300)
            ->by(hash('sha256', (string) ($request->bearerToken() ?? $request->ip()))));
    }
}
