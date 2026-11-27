<?php

namespace App\Providers;

use App\Channels\Outbound\MessageSender;
use App\Channels\WhatsApp\WhatsAppCloudSender;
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
        //
    }
}
