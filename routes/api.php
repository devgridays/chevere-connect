<?php

use App\Channels\WhatsApp\Http\WebhookReceiveController;
use App\Channels\WhatsApp\Http\WebhookVerificationController;
use App\Http\Controllers\Api\HealthController;
use Illuminate\Support\Facades\Route;

// Prefixed with /api and using the stateless "api" middleware group.
Route::get('/health', HealthController::class)->name('api.health');

// WhatsApp webhook (Meta Cloud API). Verification handshake; rate limited against token guessing.
Route::get('/webhooks/whatsapp', WebhookVerificationController::class)
    ->middleware('throttle:30,1')
    ->name('webhooks.whatsapp.verify');

// Notifications from Meta: signature checked, stored in the durable inbox, processed by a queued job.
Route::post('/webhooks/whatsapp', WebhookReceiveController::class)
    ->middleware('throttle:1200,1')
    ->name('webhooks.whatsapp.receive');
