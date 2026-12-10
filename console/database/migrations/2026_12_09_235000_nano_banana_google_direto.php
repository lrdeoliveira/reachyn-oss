<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nano Banana 3, 2.1, 2, 2 Lite e Pro pela chave DIRETA do Google (pedido do dono, 2026-12-09:
 * "vamos deixar todos disponíveis"). Até aqui só o Nano Banana 1 (gemini-2.5-flash-image) estava
 * ativo; o 2 e o Pro existiam só pelo KIE, desativados.
 *
 * A chave do Reachyn lista os cinco (GET /v1beta/models) e o Nano Banana 3 gerou de verdade num
 * teste de 2026-12-09. O engine (provider/image/google.go) aceita qualquer model id do Google.
 *
 * Crédito = mesma régua do Nano Banana 1 (cost_basis_micro / 5000). Custo por imagem 1K:
 * - 3 e 2.1: ~US$0,034 (blog do Google Cloud para o 3; o 2.1 só em fonte não oficial, mesmo preço)
 * - 2 (gemini-3.1-flash-image): US$0,067 (página de preços do Vertex)
 * - Pro (gemini-3-pro-image): US$0,134 (página de preços do Gemini API)
 * - 2 Lite: sem preço oficial encontrado; ficou com o do 3, pelo alto, até medir.
 * Todos são só do plano PAGO do Google.
 */
return new class extends Migration
{
    // slug, nome, model id, custo em micro-dólar, ordem
    private const MODELOS = [
        ['img-google-nb3', 'Nano Banana 3 (Google · aceita referência)', 'gemini-nano-banana-3', 34000, 1],
        ['img-google-nb21', 'Nano Banana 2.1 (Google · aceita referência)', 'gemini-nano-banana-2.1', 34000, 2],
        ['img-google-nb2', 'Nano Banana 2 (Google · aceita referência)', 'gemini-3.1-flash-image', 67000, 3],
        ['img-google-nb2-lite', 'Nano Banana 2 Lite (Google · aceita referência)', 'gemini-3.1-flash-lite-image', 34000, 4],
        ['img-google-nbpro', 'Nano Banana Pro (Google · aceita referência)', 'gemini-3-pro-image', 134000, 5],
    ];

    public function up(): void
    {
        foreach (self::MODELOS as [$slug, $nome, $modelo, $micro, $ordem]) {
            $dados = [
                'display_name' => $nome,
                'kind' => 'image',
                'subtype' => 'text_to_image',
                'provider' => 'google',
                'provider_model_id' => $modelo,
                'cost_credits' => (int) ceil($micro / 5000),
                'cost_basis_micro' => $micro,
                'capabilities' => json_encode(['refs' => true, 'async' => true, 'upstream' => 'Google', 'task_types' => ['Text to Image', 'Image to Image']]),
                'is_active' => true,
                'is_unstable' => false,
                'unstable_reason' => null,
                'sort_order' => $ordem,
                'min_plan' => null,
                'updated_at' => now(),
            ];
            if (DB::table('gen_models')->where('slug', $slug)->exists()) {
                DB::table('gen_models')->where('slug', $slug)->update($dados);
            } else {
                DB::table('gen_models')->insert($dados + ['slug' => $slug, 'created_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        DB::table('gen_models')->whereIn('slug', array_column(self::MODELOS, 0))->delete();
    }
};
