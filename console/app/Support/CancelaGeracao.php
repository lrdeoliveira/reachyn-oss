<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * ⛔ Cancelamento de geração pelo usuário (Central de tarefas, 2026-12-10).
 *
 * Guarda QUANDO a geração de um rascunho foi cancelada. Todo job enviado ANTES desse instante é
 * descartado: o que ainda está na fila nem começa, e o que já está rodando joga o resultado fora
 * e estorna. Job enviado DEPOIS (o usuário mandou gerar de novo) roda normal, sem ninguém
 * precisar "limpar" o cancelamento.
 */
class CancelaGeracao
{
    private const VALE_POR = 6 * 3600; // maior que o teto de qualquer job (retentativas incluídas)

    private static function chave(int $tenantId, int $draftId): string
    {
        return "geracao-cancelada:{$tenantId}:{$draftId}";
    }

    public static function marcar(int $tenantId, int $draftId): void
    {
        Cache::put(self::chave($tenantId, $draftId), microtime(true), self::VALE_POR);
    }

    /** O job enviado em $enviadoEm (0 = não se sabe: trata como antigo) foi cancelado? */
    public static function cancelada(int $tenantId, int $draftId, float $enviadoEm = 0.0): bool
    {
        $quando = Cache::get(self::chave($tenantId, $draftId));

        return is_numeric($quando) && $enviadoEm <= (float) $quando;
    }
}
