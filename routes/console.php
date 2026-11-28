<?php

use App\Webhooks\WebhookEvent;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Webhook inbox: recover unprocessed events every minute; delete old payloads daily (config/webhooks.php).
Schedule::command('connect:recover-webhook-events')->everyMinute()->withoutOverlapping();
Schedule::command('connect:recover-outbound-messages')->everyMinute()->withoutOverlapping();
Schedule::command('model:prune', ['--model' => [WebhookEvent::class]])->daily();
