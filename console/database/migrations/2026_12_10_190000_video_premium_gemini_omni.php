<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vídeo PREMIUM com áudio nativo volta com o Gemini Omni 1.2 Flash (2026-12-10).
 *
 * O premium usava o Veo 3.1 preview (vid-premium), desligado pelo Google em 22/10/2026: 404 em
 * toda tentativa, por isso o botão ⭐ do Estúdio foi escondido. O substituto oficial é o
 * `gemini-omni-1.2-flash`, pela Interactions API (engine: provider/video/omni.go).
 *
 * Entra INATIVO (is_active=false): o operador liga no Filament depois de UM teste real
 * (passo a passo em docs/PLANO-REVISAO-2026-12.md). Enquanto inativo, o botão premium não
 * aparece no Estúdio e a rota premium recusa com 422 antes de cobrar.
 *
 * PREÇO (doc oficial lida em 2026-12-10: ai.google.dev/gemini-api/docs/models/gemini-omni-flash):
 * saída de vídeo a US$12,00 por 1M tokens, 5.792 tokens por segundo em 720p (a resolução que o
 * engine pede) ⇒ US$0,069504 por segundo.
 * Somamos uma folga fixa de US$0,03 por vídeo para o que a doc cobra além do vídeo: tokens de
 * entrada (US$1,50/1M; prompt + imagem de partida) e tokens de raciocínio (cobrados como saída de
 * texto, US$9,00/1M; a doc não diz quantos — a folga cobre ~3 mil).
 *
 * Régua de crédito dos modelos pagos: cost_credits = ceil(cost_basis_micro / 5000), ou seja,
 * 1 crédito = US$0,005 (a mesma do Nano Banana e dos demais pagos).
 *   5 s:  5 × 69.504 + 30.000 = 377.520 micro-US$ ⇒ ceil(75,504)  =  76 créditos
 *  10 s: 10 × 69.504 + 30.000 = 725.040 micro-US$ ⇒ ceil(145,008) = 146 créditos
 * O preço por duração vai na faixa de qualidade (p5/p10), que é o que o console cobra. O
 * cost_credits do modelo fica no pior caso (10 s), para qualquer caminho que leia só ele.
 */
return new class extends Migration
{
    private const SLUG = 'vid-google-omni';

    private const MICRO_POR_SEGUNDO = 69504;

    private const FOLGA_MICRO = 30000;

    public static function creditos(int $segundos): int
    {
        return (int) ceil(($segundos * self::MICRO_POR_SEGUNDO + self::FOLGA_MICRO) / 5000);
    }

    public function up(): void
    {
        $dados = [
            'display_name' => 'Gemini Omni 1.2 Flash (Premium · áudio nativo)',
            'kind' => 'video',
            'subtype' => 'image_to_video',
            'provider' => 'google',
            'provider_model_id' => 'gemini-omni-1.2-flash',
            'cost_credits' => self::creditos(10),
            'cost_basis_micro' => 10 * self::MICRO_POR_SEGUNDO + self::FOLGA_MICRO,
            'capabilities' => json_encode([
                // `veo` = caminho premium (/v1/veo no engine) e o selo "premium" no catálogo do web.
                'veo' => true,
                'audio' => true,
                'async' => true,
                'upstream' => 'Google',
                'task_types' => ['Text to Video', 'Image to Video'],
                'durations' => [5, 10],
                'google' => [
                    'qualities' => [
                        ['key' => '720p', 'label' => '720p', 'p5' => self::creditos(5), 'p10' => self::creditos(10)],
                    ],
                    'default_quality' => '720p',
                ],
            ]),
            'is_unstable' => false,
            'unstable_reason' => null,
            'sort_order' => 0,
            'min_plan' => null,
            'updated_at' => now(),
        ];

        if (DB::table('gen_models')->where('slug', self::SLUG)->exists()) {
            // Rodar de novo não religa nem desliga: is_active é decisão do operador.
            DB::table('gen_models')->where('slug', self::SLUG)->update($dados);

            return;
        }
        DB::table('gen_models')->insert($dados + ['slug' => self::SLUG, 'is_active' => false, 'created_at' => now()]);
    }

    public function down(): void
    {
        DB::table('gen_models')->where('slug', self::SLUG)->delete();
    }
};
