<?php

use Illuminate\Support\Facades\Route;

// Connect has no web pages yet (dashboard comes in a later step).
Route::get('/', fn () => response('Chevere Connect', 200, ['Content-Type' => 'text/plain; charset=UTF-8']));
