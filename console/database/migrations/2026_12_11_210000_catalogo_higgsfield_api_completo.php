<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo da API da Higgsfield com o preço OFICIAL (2026-12-11, pedido do dono: "configura
 * todos os modelos disponíveis, para usar os melhores"; e depois: "muito caro gerar vídeo").
 *
 * - Preço: POST /estimate da própria API (não gera nem cobra), lido modelo a modelo em 2026-12-11,
 *   na régua do catálogo de 200 créditos por US$.
 * - Vídeo: uma faixa de qualidade por resolução (p5/p10 = 5 e 10 s). A faixa viaja até o engine
 *   no id ("bytedance/seedance-2.5@480p", GenPayload::videoGenLine) e o engine a põe no campo
 *   certo do schema (engine/internal/provider/higgsfield/models.go). A 1ª faixa é a padrão e é
 *   sempre a mais barata: rascunho barato, resolução alta só na tomada aprovada.
 * - Imagem: a variante já fica no id (preço único por imagem).
 * - Só do operador (GenModel::SO_OPERADOR): carteira pré-paga em US$.
 * - Ficam fora do catálogo (mas na tabela do engine): LTX-2.5 (US$0,09/s em 720p), Wan 2.6/2.7 e
 *   HappyHorse 1.0 (versões mais novas custam igual ou menos), Kling 2.6 e 2.5 Turbo Pro.
 *   Fora do engine também: edição/extensão de vídeo, Genjutsu, Motion Control, Cinema Studio e
 *   os estúdios de marketing (cobram por token).
 */
return new class extends Migration
{
    private const VIDEO = [
        // slug, nome, base, faixas [chave => [rótulo, US$/s]], durações, aspectos, refs_max, i2v_only, ordem
        ['vid-higgsfield-wan-3', 'Wan 3.0 (Rascunho Barato · 2 a 30 s)', 'alibaba/wan-3.0',
            ['480p' => ['480p', 0.0375], '720p' => ['720p', 0.075], '1080p' => ['1080p', 0.15]], ['16:9', '9:16', '1:1', '4:3', '3:4'], false, 30],
        ['vid-higgsfield-pixverse-6', 'PixVerse V6 (O Mais Barato · Rascunho)', 'pixverse/v6',
            ['360p' => ['360p', 0.025], '540p' => ['540p', 0.035], '720p' => ['720p', 0.045], '1080p' => ['1080p', 0.09]], ['16:9', '9:16', '1:1', '4:3', '3:4'], false, 31],
        ['vid-higgsfield-kling-25-turbo-std', 'Kling 2.5 Turbo Standard (Imagem para Vídeo Barato)', 'kling-video/v2.5-turbo/standard',
            ['720p' => ['720p', 0.0315]], [], true, 32],
        ['vid-higgsfield-kling-omni', 'Kling Omni (Referências · Primeiro e Último Quadro)', 'kling-video/omni',
            ['std' => ['720p', 0.0632], 'pro' => ['1080p', 0.0837]], ['16:9', '9:16', '1:1'], false, 33],
        ['vid-higgsfield-kling-o3', 'Kling O3 (Referências · Primeiro e Último Quadro)', 'kling-video/o3',
            ['std' => ['720p', 0.0683], 'pro' => ['1080p', 0.086]], ['16:9', '9:16', '1:1'], false, 34],
        ['vid-higgsfield-kling-3-std', 'Kling 3.0 Standard (Cinema · 720p)', 'kling-video/v3.0/std',
            ['720p' => ['720p', 0.0714]], ['16:9', '9:16', '1:1'], false, 35],
        ['vid-higgsfield-seedance-20', 'Seedance 2.0 (Cinema · Referências)', 'bytedance/seedance-2.0',
            ['480p' => ['480p', 0.0804], '720p' => ['720p', 0.1735], '1080p' => ['1080p', 0.4293]], ['16:9', '9:16', '1:1', '4:3', '3:4', '21:9'], false, 36],
        ['vid-higgsfield-kling-3-turbo', 'Kling 3.0 Turbo (Rápido)', 'kling-video/v3.0-turbo',
            ['720p' => ['720p', 0.0839], '1080p' => ['1080p', 0.1049]], ['16:9', '9:16', '1:1'], false, 37],
        ['vid-higgsfield-kling-3-pro', 'Kling 3.0 Pro (Cinema · 1080p)', 'kling-video/v3.0/pro',
            ['1080p' => ['1080p', 0.0962]], ['16:9', '9:16', '1:1'], false, 38],
        ['vid-higgsfield-wan-3-prime', 'Wan 3.0 Prime (Qualidade Alta)', 'alibaba/wan-3.0-prime',
            ['480p' => ['480p', 0.051], '720p' => ['720p', 0.105], '1080p' => ['1080p', 0.21]], ['16:9', '9:16', '1:1', '4:3', '3:4'], false, 39],
        ['vid-higgsfield-seedance-25', 'Seedance 2.5 (Cinema · 4 a 30 s)', 'bytedance/seedance-2.5',
            ['480p' => ['480p', 0.1177], '720p' => ['720p', 0.2647], '1080p' => ['1080p', 0.6518]], ['16:9', '9:16', '1:1', '4:3', '3:4', '21:9'], false, 40],
        ['vid-higgsfield-grok-15', 'Grok Imagine Video 1.5', 'xai/grok-imagine-video/v1.5',
            ['480p' => ['480p', 0.08], '720p' => ['720p', 0.14]], ['16:9', '9:16', '1:1', '4:3', '3:4'], false, 41],
        ['vid-higgsfield-happyhorse-11', 'HappyHorse 1.1', 'alibaba/happy-horse/v1.1',
            ['720p' => ['720p', 0.14], '1080p' => ['1080p', 0.18]], ['16:9', '9:16', '1:1', '4:3', '3:4'], false, 42],
        ['vid-higgsfield-minimax-h3', 'MiniMax H3 (2K)', 'minimax/h3',
            ['2k' => ['2K', 0.13]], ['16:9', '9:16', '1:1', '4:3', '3:4', '21:9'], false, 43],
        ['vid-higgsfield-kling-3-4k', 'Kling 3.0 4K', 'kling-video/v3.0/4k',
            ['4k' => ['4K', 0.3151]], ['16:9', '9:16', '1:1'], false, 44],
    ];

    private const IMAGEM = [
        // slug, nome, id com variante, US$/imagem, aspectos, refs_max, ordem
        ['img-higgsfield-soul-2', 'Soul 2 (Retrato Editorial · Moda)', 'higgsfield-ai/soul/v2/standard@1080p', 0.006, ['9:16', '16:9', '4:3', '3:4', '1:1', '2:3', '3:2'], 0, 40],
        ['img-higgsfield-soul-cinema', 'Soul Cinema (Fotografia de Cinema)', 'higgsfield-ai/soul/cinema@1080p', 0.006, ['9:16', '16:9', '4:3', '3:4', '1:1', '2:3', '3:2'], 0, 41],
        ['img-higgsfield-z-image', 'Z-Image Turbo (O Mais Barato)', 'z-image/turbo@2k', 0.015, ['1:1', '2:3', '3:2', '3:4', '4:3', '9:16', '16:9', '21:9'], 0, 42],
        ['img-higgsfield-ideogram-4', 'Ideogram 4 (Texto na Imagem)', 'ideogram/v4.0@quality', 0.10, ['1:1', '2:3', '3:2', '4:5', '5:4', '9:16', '16:9', '3:4', '4:3'], 1, 43],
        ['img-higgsfield-qwen-3', 'Qwen Image 3 (Edição por Referência)', 'alibaba/qwen-image-3@2k', 0.075, ['1:1', '2:3', '3:2', '3:4', '4:3', '9:16', '16:9', '21:9'], 3, 44],
        ['img-higgsfield-grok-2', 'Grok Imagine Image 2 (Gera e Edita · até 10 Referências)', 'xai/grok-imagine-image-2.0@2k', 0.08, ['1:1', '2:3', '3:2', '3:4', '4:3', '9:16', '16:9'], 10, 45],
        ['img-higgsfield-recraft-41', 'Recraft 4.1 (Design · Vetorial)', 'recraft/v4.1', 0.035, ['1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9'], 0, 46],
        ['img-higgsfield-recraft-41-utility', 'Recraft 4.1 Utility (Ícones · Interface)', 'recraft/v4.1/utility', 0.035, ['1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9'], 0, 47],
        ['img-higgsfield-recraft-41-pro', 'Recraft 4.1 Pro (Design · 2K)', 'recraft/v4.1/pro', 0.21, ['1:1', '2:3', '3:2', '3:4', '4:3', '4:5', '5:4', '9:16', '16:9'], 0, 48],
    ];

    /** Desligadas por esta migração: Hailuo 2.3 (768p e 5 s sai US$0,23, mais caro que Wan 3.0 720p). */
    private const DESLIGA = ['vid-higgsfield-hailuo-23'];

    public static function creditos(float $usd): int
    {
        return max(1, (int) ceil(round($usd * 200, 4)));
    }

    public function up(): void
    {
        $agora = now();
        foreach (self::VIDEO as [$slug, $nome, $base, $faixas, $aspectos, $soI2v, $ordem]) {
            $qualities = [];
            foreach ($faixas as $chave => [$rotulo, $porSeg]) {
                $qualities[] = ['key' => $chave, 'label' => $rotulo, 'p5' => self::creditos($porSeg * 5), 'p10' => self::creditos($porSeg * 10)];
            }
            $caps = [
                'task_types' => $soI2v ? ['Image to Video'] : ['Text to Video', 'Image to Video'],
                'durations' => [5, 10],
                'async' => true,
                'refs' => true, 'refs_max' => 1,
                'upstream' => 'Higgsfield',
                'usd_por_segundo' => array_map(fn ($f) => $f[1], $faixas),
                'higgsfield' => ['qualities' => $qualities, 'default_quality' => array_key_first($faixas)],
            ];
            if ($aspectos !== []) {
                $caps['aspect_ratios'] = $aspectos;
            }
            DB::table('gen_models')->updateOrInsert(['slug' => $slug], [
                'display_name' => $nome, 'kind' => 'video', 'subtype' => 'image_to_video',
                'provider' => 'higgsfield', 'provider_model_id' => $base,
                'cost_credits' => $qualities[0]['p5'],
                'cost_basis_micro' => (int) round(reset($faixas)[1] * 5 * 1_000_000),
                'capabilities' => json_encode($caps),
                'is_active' => true, 'min_plan' => null, 'sort_order' => $ordem,
                'created_at' => $agora, 'updated_at' => $agora,
            ]);
        }
        foreach (self::IMAGEM as [$slug, $nome, $id, $usd, $aspectos, $refs, $ordem]) {
            DB::table('gen_models')->updateOrInsert(['slug' => $slug], [
                'display_name' => $nome, 'kind' => 'image', 'subtype' => 'text_to_image',
                'provider' => 'higgsfield', 'provider_model_id' => $id,
                'cost_credits' => self::creditos($usd),
                'cost_basis_micro' => (int) round($usd * 1_000_000),
                'capabilities' => json_encode([
                    'task_types' => $refs > 0 ? ['Text to Image', 'Image to Image'] : ['Text to Image'],
                    'aspect_ratios' => $aspectos,
                    'refs' => $refs > 0, 'refs_max' => $refs,
                    'upstream' => 'Higgsfield', 'usd_por_imagem' => $usd,
                ]),
                'is_active' => true, 'min_plan' => null, 'sort_order' => $ordem,
                'created_at' => $agora, 'updated_at' => $agora,
            ]);
        }
        DB::table('gen_models')->whereIn('slug', self::DESLIGA)->update(['is_active' => false, 'updated_at' => $agora]);
    }

    public function down(): void
    {
        $novos = array_merge(array_column(self::VIDEO, 0), array_column(self::IMAGEM, 0));
        $antigos = ['img-higgsfield-soul-2', 'img-higgsfield-qwen-3', 'vid-higgsfield-seedance-25', 'vid-higgsfield-kling-3-pro', 'vid-higgsfield-hailuo-23'];
        DB::table('gen_models')->whereIn('slug', array_diff($novos, $antigos))->delete();
        DB::table('gen_models')->whereIn('slug', $antigos)->update(['is_active' => false]);
    }
};
