<?php

use Illuminate\Support\Facades\DB;

it('reports ok when the database answers', function () {
    $this->getJson('/api/health')
        ->assertOk()
        ->assertJson(['status' => 'ok', 'app' => 'chevere-connect', 'database' => 'ok'])
        ->assertJsonStructure(['status', 'app', 'database', 'time']);
});

it('reports degraded with 503 and no error details when the database fails', function () {
    DB::shouldReceive('connection->select')->andThrow(new RuntimeException('connection refused: secret host details'));

    $this->getJson('/api/health')
        ->assertStatus(503)
        ->assertJson(['status' => 'degraded', 'database' => 'unavailable'])
        ->assertDontSee('secret host details');
});
