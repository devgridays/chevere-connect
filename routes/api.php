<?php

use App\Http\Controllers\Api\HealthController;
use Illuminate\Support\Facades\Route;

// Prefixed with /api and using the stateless "api" middleware group.
Route::get('/health', HealthController::class)->name('api.health');
