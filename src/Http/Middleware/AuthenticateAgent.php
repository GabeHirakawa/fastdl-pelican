<?php

namespace GabeHirakawa\Fastdl\Http\Middleware;

use Closure;
use GabeHirakawa\Fastdl\Models\Agent;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateAgent
{
    public function handle(Request $request, Closure $next): Response
    {
        $agent = Agent::findByToken($request->bearerToken());
        if ($agent === null) {
            return response()->json(['error' => 'Invalid agent token.'], 401);
        }

        $agent->forceFill([
            'last_seen_at' => now(),
            'version' => mb_substr((string) $request->header('X-Fastdl-Agent-Version', $agent->version ?? ''), 0, 32) ?: null,
        ])->save();

        $request->attributes->set('fastdl_agent', $agent);

        return $next($request);
    }
}
