<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Draft;
use App\Support\CancelaGeracao;
use App\Support\EngineClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * ⛔ Cancelar geração (botão da Central de tarefas, pedido do dono em 2026-12-10).
 *
 * Antes não havia como parar um pedido: quem errava o modelo ou via a geração travar esperava
 * até 20 min pelo tempo esgotado, com um worker preso junto.
 */
class GeracaoController extends Controller
{
    /** POST /api/generation/cancel {draftIds: [..]} — cancela o que está em andamento nesses rascunhos. */
    public function cancelar(Request $r): JsonResponse
    {
        $in = $r->validate([
            'draftIds' => 'required|array|min:1|max:30',
            'draftIds.*' => 'integer|min:1',
        ]);
        $t = $r->user()?->tenant;
        abort_unless($t, 404, 'Usuário sem tenant.');

        // Só rascunhos DESTA marca: o id vem do navegador.
        $meus = Draft::where('tenant_id', $t->id)->whereIn('id', $in['draftIds'])->pluck('id');
        foreach ($meus as $id) {
            CancelaGeracao::marcar((int) $t->id, (int) $id);
        }

        // As máquinas de geração local são só do operador: ele também manda parar o que está
        // rodando nelas, para liberar a máquina e o worker na hora (cliente não as usa).
        $maquinas = null;
        if ($meus->isNotEmpty() && $r->user()->isOperator()) {
            try {
                $maquinas = EngineClient::make(15)->post('/v1/comfy/interrupt')->json('maquinas');
            } catch (\Throwable $e) {
                Log::warning('cancelar geração: engine não respondeu ao pedido de parar', ['error' => $e->getMessage()]);
            }
        }

        return response()->json(['ok' => true, 'cancelados' => $meus->values(), 'maquinas' => $maquinas]);
    }
}
