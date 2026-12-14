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
    public static function vozParaModelo(?GenModel $am, string $voiceId, string $lang, string $propria = ''): string
    {
        $vs = $am?->capabilities[$am->provider]['voices'] ?? null;
        if (! is_array($vs) || ! $vs) {
            return $voiceId;
        }
        // A voz que a marca clonou neste provedor não está na lista do catálogo, e vale.
        if ($propria !== '' && $voiceId === $propria) {
            return $voiceId;
        }
        $ids = [];
        foreach ($vs as $v) {
            $id = is_array($v) ? (string) ($v['id'] ?? '') : '';
            if ($id !== '') {
                $ids[] = $id;
            }
        }
        if ($voiceId !== '' && in_array($voiceId, $ids, true)) {
            return $voiceId;
        }
        $doIdioma = self::vozesDoIdioma($vs, $lang)[0]['id'] ?? null;

        return $doIdioma ?? ($ids[0] ?? $voiceId);
    }

    /**
     * Vozes de uma lista [{id,language,...}] para o idioma pedido. Prefere o CÓDIGO COMPLETO
     * (pt-BR não pega pt-PT; en-US não pega en-GB); só cai no prefixo do idioma ('pt', 'en')
     * quando nenhuma voz tem o código exato. Sem nenhuma do idioma, devolve [].
     *
     * @param  array<int,mixed>  $vozes
     * @return list<array>
     */
    public static function vozesDoIdioma(array $vozes, string $lang): array
    {
        $validas = array_values(array_filter($vozes, fn ($v) => is_array($v) && (string) ($v['id'] ?? '') !== ''));
        $cod = strtolower(str_replace('_', '-', trim($lang)));
        $exatas = array_values(array_filter($validas, fn ($v) => strtolower((string) ($v['language'] ?? '')) === $cod));
        if ($exatas !== []) {
            return $exatas;
        }
        $prefixo = substr($cod, 0, 2);

        return array_values(array_filter($validas, fn ($v) => str_starts_with(strtolower((string) ($v['language'] ?? '')), $prefixo)));
    }

    /**
     * Vozes do ELENCO DO PROJETO inteiro (todas as falas de todas as cenas): cada PERSONAGEM ganha
     * uma voz própria do modelo e a mantém em todas as cenas. A atribuição é feita UMA vez, na ordem
     * de aparição — calculada por cena, o mesmo personagem trocava de voz e personagens diferentes
     * repetiam a mesma. Voz de origem que já é do modelo fica; as demais pegam as livres do idioma.
     * Modelo sem lista própria → cada personagem fica com a voz de origem.
     *
     * @param  array<string,string>  $personagens  nome → voz de origem ('' = sem voz definida)
     * @return array<string,string> nome → voz a usar
     */
    public static function vozesDoProjeto(?GenModel $am, array $personagens, string $lang): array
    {
        $vs = $am?->capabilities[$am->provider]['voices'] ?? null;
        if (! is_array($vs) || ! $vs) {
            return array_map('strval', $personagens);
        }
        $todas = array_values(array_filter(array_map(fn ($v) => is_array($v) ? (string) ($v['id'] ?? '') : '', $vs)));
        $doIdioma = array_values(array_filter(array_map(fn ($v) => (string) $v['id'], self::vozesDoIdioma($vs, $lang)))) ?: $todas;
        $reservadas = array_values(array_filter($personagens, fn ($id) => in_array((string) $id, $todas, true)));
        $livres = array_values(array_diff($doIdioma, $reservadas)) ?: $doIdioma;
        $mapa = [];
        $k = 0;
        foreach ($personagens as $nome => $origem) {
            if (in_array((string) $origem, $todas, true)) {
                $mapa[$nome] = (string) $origem;
            } else {
                $mapa[$nome] = $livres[$k % count($livres)];
                $k++;
            }
        }

        return $mapa;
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
        $doIdioma = array_values(array_filter(array_map(fn ($v) => (string) $v['id'], self::vozesDoIdioma($vs, $lang)))) ?: $todas;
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

    /**
     * Preço (créditos) de UM clipe de `$segundos` s. Padrão do catálogo: p5 para ≤ 9 s, p10 para
     * ≥ 10 s, senão cost_credits. Modelos da HeyGen cobram POR SEGUNDO: fora de 5/10 s o preço
     * sai proporcional ao p5 do próprio catálogo (p5 / 5 por segundo, arredondado pra cima) —
     * sem isso um clipe de 6 ou 8 s era cobrado como 5 s.
     */
    public static function precoClipe(?GenModel $gm, ?array $q, int $segundos): ?int
    {
        $segundos = max(1, $segundos);
        $p5 = isset($q['p5']) && is_numeric($q['p5']) ? (int) $q['p5'] : null;
        if ($gm?->provider === 'heygen' && $p5 !== null && ! in_array($segundos, [5, 10], true)) {
            return (int) ceil($p5 / 5 * $segundos);
        }
        $p = $q[$segundos >= 10 ? 'p10' : 'p5'] ?? $q['p5'] ?? null;

        return $p !== null ? (int) $p : $gm?->cost_credits;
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
        } elseif ($vm->provider === 'higgsfield') {
            // A faixa (resolução/modo) viaja no id: "base@480p". O engine põe no campo certo do
            // schema de cada workflow (provider/higgsfield/models.go). Sem escolha → padrão/1ª.
            $q = $quality ?? self::quality($vm, null);
            if (! empty($q['key']) && ! str_contains((string) $vm->provider_model_id, '@')) {
                $line['primary'] = $vm->provider_model_id.'@'.$q['key'];
            }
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
