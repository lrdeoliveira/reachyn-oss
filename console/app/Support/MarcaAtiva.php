<?php

namespace App\Support;

use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Http\Request;

/**
 * Fonte ÚNICA da marca (tenant) de uma requisição.
 *
 * A web manda a marca ATIVA no header `X-Tenant-Id` (web/lib/api.ts). O TenantScope e o RLS do
 * Postgres (`app.current_tenant`) já usam essa marca; o controller TAMBÉM precisa usá-la, senão
 * numa organização com 2 marcas a leitura filtra a marca B e a gravação vai para a A (e com RLS o
 * banco recusa). Por isso: em código de requisição HTTP/MCP NUNCA use `$user->tenant` nem
 * `$user->tenant_id` (é a marca PADRÃO do usuário) — chame `MarcaAtiva::de($request)`.
 *
 * Regra de resolução (a mesma do TenantScope): header/`__tenant` válido e da MESMA organização do
 * usuário → essa marca; ausente ou de outra org → ignorado e vale a marca padrão do usuário.
 *
 * Fora de requisição (job, comando, scheduler, piloto) não existe "marca ativa": a marca vem do
 * objeto que está sendo processado (rascunho, piloto, rodada, job) — não chame isto lá.
 */
class MarcaAtiva
{
    /** A marca ativa, ou null se o usuário não tem nenhuma. */
    public static function de(Request|User|null $quem): ?Tenant
    {
        [$user, $request] = self::partes($quem);

        return $user ? TenantScope::activeTenant($user, $request) : null;
    }

    public static function id(Request|User|null $quem): ?int
    {
        [$user, $request] = self::partes($quem);

        return $user ? TenantScope::activeTenantId($user, $request) : null;
    }

    /** A marca ativa ou 404 "Usuário sem tenant." (mesmo contrato dos antigos helpers privados). */
    public static function obrigatoria(Request|User|null $quem): Tenant
    {
        $t = self::de($quem);
        abort_unless($t, 404, 'Usuário sem tenant.');

        return $t;
    }

    public static function idObrigatorio(Request|User|null $quem): int
    {
        return (int) self::obrigatoria($quem)->id;
    }

    /** @return array{0: ?User, 1: ?Request} */
    private static function partes(Request|User|null $quem): array
    {
        if ($quem instanceof User) {
            return [$quem, null];
        }
        $user = $quem?->user();

        return [$user instanceof User ? $user : null, $quem];
    }
}
