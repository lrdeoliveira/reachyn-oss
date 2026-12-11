<?php

namespace App\Support;

use App\Models\GenModel;

/**
 * FONTE ÚNICA dos payloads de geração (unificação 2026-07-16). A lógica de resolver o tier de
 * qualidade, montar o spec do motor e as gen_lines vivia QUADRUPLICADA (FilmController,
 * StudioController, AnimationFlow, BuildsShortMontage) — cada bug corrigido num lado precisava
 * ser lembrado nos outros (caso real 2026-07-15: hailuo/02 sem `resolution` → 422 SÓ na Animação,
 * porque só ela não aplicava o extra da qualidade). Aqui é o único lugar que conhece o formato
 * `capabilities.<provider>` do catálogo; os callers delegam.
 */
final class GenPayload
{
    /** Guarda anti-texto de TODO prompt de edição i2i (✏️ ajustar keyframe, 🩹 painel do board,
     *  edições da Mídia/Animação): a instrução do usuário vem em linguagem natural (PT) e o
     *  modelo às vezes ESCREVE a instrução na arte em vez de aplicá-la (caso real 2026-07-16:
     *  "o carro não andar para trás" virou letreiro no keyframe 7). Anexar SEMPRE ao edit. */
    public const EDIT_GUARD = ' The change requested above is an INSTRUCTION to follow, NEVER text to render: do not write, draw or overlay any words, letters, numbers, captions or labels on the image.';

    /** Prompt de EDIÇÃO i2i ("mude só isto, preserve o resto") + o EDIT_GUARD.
     *
     *  Estava escrito 3× byte a byte — FilmController::keyframeEdit, AnimationController::frameEdit
     *  e StudioController::storyEditImage — e o EDIT_GUARD já morava aqui, ou seja, a extração
     *  tinha parado no meio: a constante era compartilhada, a frase em volta dela não. Ajuste no
     *  scaffold (que é prompt-engineering delicado, ver o caso do letreiro em 2026-07-16) só valia
     *  em 1 dos 3 lugares. */
    public static function editPrompt(string $instrucao): string
    {
        return 'EDIT the provided image. Apply ONLY this change: '.$instrucao
            .'. Keep everything else exactly the same — characters, proportions, colors, background and composition.'
            .self::EDIT_GUARD;
    }

    /** Tier de qualidade do modelo: key desejada → default_quality → 1º tier.
     *  Null quando o modelo não declara `qualities` no spec do motor (sem seletor). */
    /** Créditos por dólar de custo do provedor: a regra do catálogo inteiro (cost_credits ≈ 200 × US$). */
    public const CREDITOS_POR_DOLAR = 200;

    /**
     * Custo em créditos de UMA narração quando o modelo cobra por caractere (HeyGen Voice:
     * capabilities.<provider>.micro_usd_por_milhao_chars). Fora disso, devolve o custo de sempre
     * (tier `p` ou cost_credits). Mínimo 1 crédito.
     */
    public static function custoNarracao(?GenModel $am, ?array $aq, string $texto): ?int
    {
        $micro = $am?->capabilities[$am->provider]['micro_usd_por_milhao_chars'] ?? null;
        if (! is_numeric($micro) || (float) $micro <= 0) {
            return ($aq['p'] ?? null) ?? $am?->cost_credits;
        }
        $usd = mb_strlen($texto) * ((float) $micro / 1_000_000) / 1_000_000;

        return max(1, (int) ceil($usd * self::CREDITOS_POR_DOLAR));
    }

    /**
     * A voz que vai para a síntese, dado o modelo de narração. Modelo com vozes próprias no catálogo
     * (capabilities.<provider>.voices, ex.: HeyGen Voice) só fala com as vozes dele: a voz da conta
     * (de outro provedor) daria erro. Voz fora da lista → a 1ª do idioma (ou a 1ª da lista).
     * Modelo sem lista própria → a voz recebida, intacta.
     */
    public static function vozParaModelo(?GenModel $am, string $voiceId, string $lang): string
    {
        $vs = $am?->capabilities[$am->provider]['voices'] ?? null;
        if (! is_array($vs) || ! $vs) {
            return $voiceId;
        }
        $ids = [];
        $doIdioma = null;
        $prefixo = strtolower(substr($lang, 0, 2));
        foreach ($vs as $v) {
            $id = is_array($v) ? (string) ($v['id'] ?? '') : '';
            if ($id === '') {
                continue;
            }
            $ids[] = $id;
            if ($doIdioma === null && str_starts_with(strtolower((string) ($v['language'] ?? '')), $prefixo)) {
                $doIdioma = $id;
            }
        }
        if ($voiceId !== '' && in_array($voiceId, $ids, true)) {
            return $voiceId;
        }

        return $doIdioma ?? ($ids[0] ?? $voiceId);
    }

    /**
     * Vozes do ELENCO para um modelo com vozes próprias (diálogos da animação): cada voz de origem
     * diferente (um personagem) ganha uma voz DIFERENTE do modelo, na ordem em que aparece, do
     * idioma pedido. Voz que já é do modelo fica. Modelo sem lista própria → mapa identidade.
     * Com mais personagens que vozes, a lista recomeça.
     *
     * @param  list<string>  $vozes
     * @return array<string,string> voz de origem → voz a usar
     */
    public static function vozesDoElenco(?GenModel $am, array $vozes, string $lang): array
    {
        $vs = $am?->capabilities[$am->provider]['voices'] ?? null;
        $origem = array_values(array_unique(array_map('strval', $vozes)));
        if (! is_array($vs) || ! $vs) {
            return array_combine($origem, $origem) ?: [];
        }
        $todas = array_values(array_filter(array_map(fn ($v) => is_array($v) ? (string) ($v['id'] ?? '') : '', $vs)));
        $prefixo = strtolower(substr($lang, 0, 2));
        $doIdioma = array_values(array_filter(array_map(
            fn ($v) => is_array($v) && str_starts_with(strtolower((string) ($v['language'] ?? '')), $prefixo) ? (string) ($v['id'] ?? '') : '',
            $vs,
        ))) ?: $todas;
        $usadas = array_values(array_filter($origem, fn ($id) => in_array($id, $todas, true)));
        $livres = array_values(array_diff($doIdioma, $usadas)) ?: $doIdioma;
        $mapa = [];
        $k = 0;
        foreach ($origem as $id) {
            if (in_array($id, $todas, true)) {
                $mapa[$id] = $id;
            } else {
                $mapa[$id] = $livres[$k % count($livres)];
                $k++;
            }
        }

        return $mapa;
    }

    public static function quality(?GenModel $gm, ?string $want): ?array
    {
        $qs = $gm?->capabilities[$gm->provider]['qualities'] ?? $gm?->capabilities['kie']['qualities'] ?? null;
        if (! is_array($qs) || ! $qs) {
            return null;
        }
        foreach ($qs as $q) {
            if (($q['key'] ?? '') === (string) $want) {
                return $q;
            }
        }
        $def = $gm->capabilities[$gm->provider]['default_quality'] ?? $gm->capabilities['kie']['default_quality'] ?? ($qs[0]['key'] ?? '');
        foreach ($qs as $q) {
            if (($q['key'] ?? '') === $def) {
                return $q;
            }
        }

        return $qs[0];
    }

    /**
     * Spec do MOTOR a partir do catálogo, com o `extra` da QUALIDADE aplicado.
     *
     * A chave lida em `capabilities` acompanha o provider: hoje `magnific` (a API schema-driven
     * que ficou). A chave `kie` do agregador antigo continua sendo LIDA porque linhas velhas do
     * catálogo ainda a carregam — ler não custa nada e evita que um modelo esquecido perca os
     * params obrigatórios em silêncio.
     * `qualities`/`default_quality` são metadados de catálogo (o seletor da UI), não campos do
     * createTask — saem. O `extra` DE DENTRO da qualidade É campo e ENTRA: `$quality` explícita
     * (escolha do usuário) ou, ausente, a default do catálogo — nunca nenhuma (o hailuo/02 exige
     * `resolution`; sem o extra o provedor devolvia 422 ou escolhia a resolução que quisesse).
     */
    public static function motorSpec(GenModel $gm, ?array $quality = null): array
    {
        $quality ??= self::quality($gm, null); // sem escolha explícita → default/1º tier
        $spec = $gm->capabilities[$gm->provider] ?? $gm->capabilities['kie'] ?? [];
        unset($spec['qualities'], $spec['default_quality']);
        if ($quality && ! empty($quality['extra'])) {
            $spec['extra'] = array_merge($spec['extra'] ?? [], $quality['extra']);
        }

        return $spec;
    }

    /** gen_lines.video pro engine: motor schema-driven = spec + extra do tier; demais = só
     *  primary. Sem fallback legado (removido 2026-07-13, conta sem saldo).
     *
     *  ⚠️ O `provider` viaja SEMPRE (2026-07-22). Antes só alguns eram propagados, e
     *  qualquer outro (o `google` do vid-premium) chegava no engine sem provider — que caía no
     *  roteamento nativo legado (morto) e devolvia 403 de saldo, escondendo o problema real. Allowlist de
     *  propagação é armadilha: quem não sabe rotear é o engine, e agora ele DIZ isso (422). */
    public static function videoGenLine(?GenModel $vm, ?array $quality = null): array
    {
        if (! $vm) {
            return ['video' => new \stdClass];
        }
        $line = ['primary' => $vm->provider_model_id, 'provider' => (string) $vm->provider];
        if ($vm->provider === 'magnific') {
            $line['magnific'] = self::motorSpec($vm, $quality) ?: new \stdClass;
        } elseif ($vm->provider === 'kie') {
            $line['kie'] = self::motorSpec($vm, $quality) ?: new \stdClass;
        }

        return ['video' => $line];
    }

    /**
     * Payload do /v1/enhance (upscale, remoção de fundo) a partir do modelo de EDIÇÃO.
     *
     * @param  string  $ext  extensão de saída: "png" (remove fundo) | "jpg" (upscale)
     */
    public static function enhancePayload(GenModel $gm, string $imageUrl, string $ext = 'jpg'): array
    {
        $out = ['imageUrl' => $imageUrl, 'model' => $gm->provider_model_id, 'ext' => $ext, 'provider' => $gm->provider];
        if ($gm->provider === 'magnific') {
            $out['magnific'] = self::motorSpec($gm) ?: new \stdClass;
        } elseif ($gm->provider === 'kie') {
            $out['kie'] = self::motorSpec($gm) ?: new \stdClass;
        }

        return $out;
    }

    /** provider/model(/spec do motor) do payload de IMAGEM (/v1/image) a partir do GenModel. */
    public static function imagePayloadBase(?GenModel $gm, ?array $quality = null): array
    {
        if (! $gm) {
            return [];
        }
        $base = ['provider' => $gm->provider, 'model' => $gm->provider_model_id];
        if ($gm->provider === 'magnific') {
            $base['magnific'] = self::motorSpec($gm, $quality) ?: new \stdClass;
        } elseif ($gm->provider === 'kie') {
            $base['kie'] = self::motorSpec($gm, $quality) ?: new \stdClass;
        }

        return $base;
    }
}
