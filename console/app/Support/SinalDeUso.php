<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 📈 Registro dos sinais de uso (tabela `sinais_de_uso`, plano Physia fase 0).
 *
 * Eventos: roteiro_gerado, texto_gerado, texto_editado, publicado. Medir nunca pode derrubar a
 * ação medida: qualquer falha aqui vira só um aviso no log.
 */
final class SinalDeUso
{
    public const EVENTOS = ['roteiro_gerado', 'texto_gerado', 'texto_editado', 'publicado'];

    /** A checagem de fatos do engine (FatosSemLastro) sinaliza com este começo. */
    public static function temAvisoDeFatos(array $flags): bool
    {
        foreach ($flags as $f) {
            if (is_string($f) && str_starts_with($f, 'confira os fatos')) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string,mixed>  $dados */
    public static function registrar(int $tenantId, ?int $draftId, string $evento, array $dados = []): void
    {
        if (! in_array($evento, self::EVENTOS, true)) {
            return;
        }
        try {
            // Savepoint: se o banco recusar (ex.: RLS com a marca ativa diferente da peça), o erro
            // não pode abortar a transação em que a publicação/geração está (no Postgres, depois
            // de um erro tudo na transação falha com "current transaction is aborted").
            DB::transaction(fn () => DB::table('sinais_de_uso')->insert([
                'tenant_id' => $tenantId,
                'draft_id' => $draftId,
                'evento' => $evento,
                'dados' => $dados === [] ? null : json_encode($dados, JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]));
        } catch (\Throwable $e) {
            Log::warning('sinal de uso não registrado', ['evento' => $evento, 'erro' => $e->getMessage()]);
        }
    }
}
