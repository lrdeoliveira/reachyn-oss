<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AnimationProject;
use App\Models\Connection;
use App\Models\Draft;
use App\Models\Publication;
use App\Support\MarcaAtiva;
use Illuminate\Http\Request;

/**
 * S3: estado do checklist de primeiro uso — DERIVADO ao vivo do banco (sem tabela nova).
 *
 * Connection/Draft/Publication têm global scope por tenant; AnimationProject NÃO tem o trait
 * BelongsToTenant → escopo EXPLÍCITO aqui (sem isso, projeto de QUALQUER tenant marcava o
 * passo "Estúdio" pra todo mundo — vazamento cross-tenant do booleano).
 */
class OnboardingController extends Controller
{
    public function show(Request $request): array
    {
        $t = MarcaAtiva::de($request);

        // "Publicou" = pelo menos UMA entrega real. O arquivo (Publication) também guarda
        // falhas totais (status 'falhou', nenhuma rede ok) — essas NÃO contam.
        $entregue = Publication::query()->whereIn('status', ['publicado', 'parcial'])->exists();
        $soFalhas = ! $entregue && Publication::query()->exists();

        return [
            'ok' => true,
            // Ids pra o navegador separar a dispensa do checklist por usuário e marca.
            'user_id' => $request->user()->id,
            'tenant_id' => $t?->id,
            'steps' => [
                'researched' => Draft::query()->whereNotNull('research')->exists(),
                'connected' => Connection::query()->exists(),
                'media' => Draft::query()->whereRaw("coalesce(cast(media as text),'[]') <> '[]'")->exists(),
                'studio' => $t !== null && AnimationProject::where('tenant_id', $t->id)->exists(),
                'published' => $entregue,
                // Só há tentativas e todas falharam: o passo vira "Resolver publicação".
                'publish_failed' => $soFalhas,
            ],
        ];
    }
}
