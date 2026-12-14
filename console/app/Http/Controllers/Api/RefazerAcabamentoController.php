<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\RefazerAcabamentoJob;
use App\Models\Draft;
use App\Support\MarcaAtiva;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * POST /api/media/refazer-acabamento { draft_id, id } — reenfileira SÓ o acabamento que faltou
 * (corte da música, títulos, volume) sobre o original já salvo. Não gera de novo e não cobra:
 * a geração já foi paga e o acabamento roda no ffmpeg-service (custo zero em créditos).
 */
class RefazerAcabamentoController extends Controller
{
    public function __invoke(Request $r): JsonResponse
    {
        $t = MarcaAtiva::obrigatoria($r);
        $draftId = (int) $r->input('draft_id');
        $mediaId = (string) $r->input('id');

        // Marca errada = 404 (o rascunho de outra marca nem aparece).
        $d = Draft::where('tenant_id', $t->id)->find($draftId);
        $item = $d ? collect($d->media ?? [])->first(fn ($m) => is_array($m) && $mediaId !== '' && (string) ($m['id'] ?? '') === $mediaId) : null;
        abort_unless($item, 404, 'Item não encontrado.');

        $pendente = is_array($item['pendente'] ?? null) ? array_filter($item['pendente']) : [];
        if ($pendente === []) {
            return response()->json(['ok' => false, 'error' => 'Esse item não tem acabamento pendente.'], 422);
        }

        // Trava atômica: o duplo clique (ou outra aba) não enfileira duas vezes.
        if (! Cache::add(RefazerAcabamentoJob::chave($d->id, $mediaId), 1, now()->addMinutes(15))) {
            return response()->json(['ok' => false, 'andamento' => true, 'error' => 'O acabamento já está sendo refeito.'], 409);
        }
        RefazerAcabamentoJob::dispatch($d->id, $mediaId);

        return response()->json(['ok' => true, 'andamento' => true, 'message' => 'Refazendo o acabamento sobre o original — não gera de novo nem cobra.'], 202);
    }
}
