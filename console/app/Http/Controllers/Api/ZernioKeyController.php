<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Profile;
use App\Models\ZernioKey;
use App\Services\ZernioPool;
use App\Services\ZernioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Contas Zernio do operador (várias, para somar as redes grátis de cada uma). Operador-only.
 * Nunca devolve a chave em claro.
 */
class ZernioKeyController extends Controller
{
    private function gate(Request $r): void
    {
        abort_unless($r->user()?->isOperator(), 403, 'Restrito a operadores.');
    }

    private function linha(string $id, string $label, int $vagas, bool $ativa, bool $principal, array $sit, int $perfis, bool $original = false): array
    {
        return [
            'id' => $id, 'label' => $label, 'free_slots' => $vagas, 'is_active' => $ativa, 'is_primary' => $principal,
            'original' => $original, 'status' => $sit['status'], 'used' => $sit['usadas'], 'free_left' => $sit['livres'],
            'profiles' => $perfis,
        ];
    }

    public function index(Request $r, ZernioService $zernio, ZernioPool $pool): JsonResponse
    {
        $this->gate($r);
        $contas = [];
        if (in_array(ZernioService::LEGACY, $zernio->contas(), true)) {
            $contas[] = $this->linha('original', 'Conta original (Chaves API / .env)', (int) config('services.zernio.legacy_free_slots', 2),
                true, false, $pool->situacao(ZernioService::LEGACY),
                Profile::withoutGlobalScopes()->whereNull('zernio_key_id')->whereNotNull('zernio_profile_id')->count(), true);
        }
        foreach (ZernioKey::doOperador()->orderBy('id')->get() as $k) { // contas próprias de clientes não são do pool
            $contas[] = $this->linha((string) $k->id, $k->label, $k->free_slots, $k->is_active, $k->is_primary,
                $pool->situacao($k->id), $k->profiles()->count());
        }
        $ok = array_filter($contas, fn ($c) => $c['status'] === 'ok');

        return response()->json(['ok' => true, 'contas' => $contas, 'resumo' => [
            'gratis_total' => array_sum(array_column($ok, 'free_slots')),
            'gratis_livres' => array_sum(array_column($ok, 'free_left')),
            'redes' => array_sum(array_map(fn ($c) => (int) $c['used'], $ok)),
        ]]);
    }

    /** POST { label, api_key, free_slots? } — testa a chave antes de gravar. */
    public function store(Request $r): JsonResponse
    {
        $this->gate($r);
        $d = $r->validate([
            'label' => ['required', 'string', 'max:80'],
            'api_key' => ['required', 'string', 'max:500'],
            'free_slots' => ['nullable', 'integer', 'min:0', 'max:50'],
        ]);
        $key = trim($d['api_key']);
        $resp = Http::withToken($key)->acceptJson()->timeout(15)->get('https://api.zernio.com/v1/profiles');
        if ($resp->status() === 402) {
            return response()->json(['ok' => false, 'error' => 'Essa conta Zernio está pausada por falta de pagamento.'], 422);
        }
        if (! $resp->successful()) {
            return response()->json(['ok' => false, 'error' => 'O Zernio recusou a chave (HTTP '.$resp->status().').'], 422);
        }
        $k = ZernioKey::create(['label' => trim($d['label']), 'api_key' => $key, 'free_slots' => $d['free_slots'] ?? 2]);

        return response()->json(['ok' => true, 'id' => (string) $k->id]);
    }

    /** PATCH { label?, free_slots?, is_active?, is_primary? } — principal é uma só. */
    public function update(Request $r, ZernioKey $zernioKey): JsonResponse
    {
        $this->gate($r);
        $d = $r->validate([
            'label' => ['sometimes', 'string', 'max:80'],
            'free_slots' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'is_active' => ['sometimes', 'boolean'],
            'is_primary' => ['sometimes', 'boolean'],
        ]);
        DB::transaction(function () use ($d, $zernioKey) {
            if (! empty($d['is_primary'])) {
                ZernioKey::where('id', '!=', $zernioKey->id)->update(['is_primary' => false]);
            }
            $zernioKey->update($d);
        });

        return response()->json(['ok' => true]);
    }

    /** Só apaga conta sem perfil: o profile do Zernio não sai de lá, então o perfil ficaria órfão. */
    public function destroy(Request $r, ZernioKey $zernioKey): JsonResponse
    {
        $this->gate($r);
        $n = $zernioKey->profiles()->count();
        if ($n > 0) {
            return response()->json(['ok' => false, 'error' => "Essa conta tem {$n} perfil(is). Desative em vez de remover."], 422);
        }
        $zernioKey->delete();

        return response()->json(['ok' => true]);
    }
}
