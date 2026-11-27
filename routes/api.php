<?php

use App\Channels\WhatsApp\Http\WebhookVerificationController;
use App\Http\Controllers\Api\HealthController;
use Illuminate\Support\Facades\Route;

// Prefixed with /api and using the stateless "api" middleware group.
Route::get('/health', HealthController::class)->name('api.health');

// WhatsApp webhook (Meta Cloud API). Verification handshake; rate limited against token guessing.
Route::get('/webhooks/whatsapp', WebhookVerificationController::class)
    ->middleware('throttle:30,1')
    ->name('webhooks.whatsapp.verify');
