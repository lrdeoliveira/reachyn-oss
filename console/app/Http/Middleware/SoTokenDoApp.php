<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * A API do app (/api/*) só aceita o token efêmero do navegador (ability 'studio', 15 min) ou a
 * sessão. O token de integração (ability 'mcp', até 180 dias) vale só para as ferramentas MCP
 * (/mcp), que têm lista fechada do que podem fazer. Antes, um token 'mcp' vazado abria a API
 * inteira: conexões, publicação, conta. Revisão de segurança de 2026-12-10.
 */
class SoTokenDoApp
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        if ($token instanceof PersonalAccessToken && ! $token->can('studio')) {
            return response()->json(['ok' => false, 'error' => 'Este token não vale para a API do app.'], 403);
        }

        return $next($request);
    }
}
