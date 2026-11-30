<?php

use App\Api\V1\BusinessController;
use App\Api\V1\ConversationController;
use App\Api\V1\InboundEmailController;
use App\Api\V1\StatusController;
use App\Api\V1\WhatsAppChannelController;
use App\Channels\Email\Http\ResendInboundController;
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

// Forwarded emails (Resend receiving). Svix signature checked; stored in the durable inbox; processed by a queued job.
Route::post('/webhooks/resend/inbound', ResendInboundController::class)
    ->middleware('throttle:1200,1')
    ->name('webhooks.resend.inbound');

// Versioned API for trusted callers (first: the Chévere IA dashboard). Bearer token per API client; scopes per route.
Route::prefix('v1')->middleware('throttle:connect-api')->group(function (): void {
    Route::get('/status', StatusController::class)->middleware('api.client:ops:read');
    Route::get('/businesses/{slug}', [BusinessController::class, 'show'])->middleware('api.client:businesses:read');
    Route::put('/businesses/{slug}', [BusinessController::class, 'upsert'])->middleware('api.client:businesses:write');
    Route::put('/businesses/{slug}/channels/whatsapp', [WhatsAppChannelController::class, 'upsert'])->middleware('api.client:channels:write');
    Route::get('/businesses/{slug}/inbound-email', [InboundEmailController::class, 'show'])->middleware('api.client:businesses:read');
    Route::put('/businesses/{slug}/inbound-email', [InboundEmailController::class, 'upsert'])->middleware('api.client:channels:write');
    Route::get('/businesses/{slug}/conversations', [ConversationController::class, 'index'])->middleware('api.client:conversations:read');
    Route::get('/businesses/{slug}/conversations/{conversation}/messages', [ConversationController::class, 'messages'])->middleware('api.client:conversations:read');
    Route::post('/businesses/{slug}/conversations/{conversation}/messages', [ConversationController::class, 'reply'])->middleware('api.client:messages:send');
});
