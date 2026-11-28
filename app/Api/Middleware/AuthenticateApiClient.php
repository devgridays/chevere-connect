<?php

namespace App\Api\Middleware;

use App\Api\ApiClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer token → API client. Usage: ->middleware('api.client:conversations:read').
 * 401 without a valid, unrevoked token; 403 without the scope.
 */
class AuthenticateApiClient
{
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $token = $request->bearerToken();
        $client = is_string($token) && str_starts_with($token, 'cc_') ? ApiClient::findByToken($token) : null;
        if ($client === null) {
            return response()->json(['error' => 'unauthenticated'], 401);
        }
        foreach ($scopes as $scope) {
            if (! $client->can($scope)) {
                return response()->json(['error' => 'forbidden', 'missing_scope' => $scope], 403);
            }
        }
        if ($client->last_used_at === null || $client->last_used_at->lt(now()->subMinute())) {
            $client->forceFill(['last_used_at' => now()])->saveQuietly();
        }
        $request->attributes->set(ApiClient::class, $client);

        return $next($request);
    }
}
