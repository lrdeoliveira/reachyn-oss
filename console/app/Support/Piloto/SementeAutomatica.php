<?php

namespace App\Support\Piloto;

use App\Models\Piloto;
use App\Models\Tenant;
use App\Support\CanalDoPerfil;
use App\Support\Pauta;

/**
 * Assunto AUTOMÁTICO do piloto: quando nem o dia nem o piloto trazem assunto, o motor semeia a
 * busca de temas com o que a marca já tem. Ordem (a primeira fonte que existir):
 *
 *  1. backlog de temas anotado no canal do perfil de publicação;
 *  2. temas dos vídeos e posts já feitos pela marca (Pauta::produzidos) e das peças do piloto;
 *  3. a descrição da marca (voz da marca, `tenants.brand_voice`), a primeira frase.
 *
 * Com mais de um candidato, a semente gira (uma por peça automática), para a série não ficar
 * presa a um tema só. Sem nada, devolve null e a peça para pedindo um assunto.
 * (`tenants.search_keys` são chaves de API de busca, não nicho: não servem de semente.)
 */
final class SementeAutomatica
{
    public const PREFIXO = 'automático: ';

    public const SEM_SEMENTE = 'Escreva um assunto geral ou do dia: a marca ainda não tem nicho cadastrado para o automático.';

    private const MAX_CANDIDATAS = 8;

    /**
     * @param  ?int  $perfilId  perfil de publicação da peça (o backlog é por perfil)
     * @param  int  $giro  quantas peças automáticas já nasceram (escolhe a semente da vez)
     */
    public static function de(Piloto $p, ?int $perfilId, int $giro = 0): ?string
    {
        $tid = (int) $p->tenant_id;
        $candidatas = [];
        $perfil = CanalDoPerfil::perfil($tid, $perfilId);
        foreach ($perfil ? (array) (CanalDoPerfil::de($perfil)['backlog'] ?? []) : [] as $tema) {
            $candidatas[] = (string) $tema;
        }
        foreach (Pauta::produzidos($tid) as $x) {
            $candidatas[] = (string) $x['tema'];
        }
        $vistos = [];
        $unicas = [];
        foreach ($candidatas as $c) {
            $c = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $c)), 0, 120);
            if (mb_strlen($c) >= 3 && ! isset($vistos[mb_strtolower($c)])) {
                $vistos[mb_strtolower($c)] = true;
                $unicas[] = $c;
            }
            if (count($unicas) >= self::MAX_CANDIDATAS) {
                break;
            }
        }
        if ($unicas !== []) {
            return $unicas[$giro % count($unicas)];
        }

        $voz = trim((string) Tenant::withoutGlobalScopes()->whereKey($tid)->value('brand_voice'));
        if ($voz !== '') {
            $frase = trim((string) (preg_split('/(?<=[.!?\n])\s+/u', $voz)[0] ?? ''));
            $frase = mb_substr(rtrim($frase, ".!? \t"), 0, 120);

            return mb_strlen($frase) >= 3 ? $frase : null;
        }

        return null;
    }
}
