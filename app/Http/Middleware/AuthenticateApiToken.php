<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateApiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $plainToken = $request->bearerToken();

        if (! is_string($plainToken) || trim($plainToken) === '') {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $hash = hash('sha256', trim($plainToken));

        $apiToken = ApiToken::query()
            ->with('user')
            ->where('token_hash', $hash)
            ->first();

        if ($apiToken === null || $apiToken->user === null) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $apiToken->forceFill(['last_used_at' => now('UTC')])->saveQuietly();

        Auth::setUser($apiToken->user);
        $request->setUserResolver(static fn () => $apiToken->user);

        return $next($request);
    }
}
