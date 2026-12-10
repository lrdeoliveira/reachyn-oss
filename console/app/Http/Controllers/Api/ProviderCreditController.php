<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Saldo das contas nos PROVEDORES de IA. Duas rotas, o MESMO payload:
 *   - GET /api/provider-credit         → contador da sidebar do operador (histórico)
 *   - GET /api/admin/provider-balances → painel da página Chaves & API (nome explícito)
 *
 * POR QUE EXISTE: o saldo do provedor é o que quebra a geração paga quando zera, e não havia
 * onde ver isso sem entrar no painel de cada um. Em 2026-07-20 o saldo do KIE acabou e o sintoma
 * chegou como "geração falhando", não como "acabou o crédito" — este painel encurta esse caminho.
 * 2026-08-01: mesma lógica pro Higgsfield (bridge no host, conta de assinatura Plus).
 * 2026-08-02: ElevenLabs entra medido em CARACTERES (não em créditos) — a conta lá é uma cota
 * mensal que reseta, então o que interessa é usado/limite + a data do reset, não um saldo solto.
 *
 * NÃO CONFUNDIR com /api/usage, que é a cota do PLANO do cliente (créditos internos). Aqui é
 * dinheiro/crédito real na conta do provedor, e por isso:
 *   - só OPERADOR vê (403 pro resto): é informação de bastidor e cita o provedor pelo nome,
 *     o que fere o white-label (guideline #6) se vazar pra cliente;
 *   - a chave/token NUNCA vai pro navegador nem pro log — quem fala com o provedor é o servidor;
 *   - cache curto (60s no painel completo, 5min por provedor): saldo muda devagar e um refresh
 *     de tela não pode virar rajada de requisição no provedor.
 *
 * FONTES (todas verificadas em produção, não deduzidas):
 *   - ElevenLabs: GET https://api.elevenlabs.io/v1/user/subscription (header xi-api-key) →
 *     character_count / character_limit / next_character_count_reset_unix / tier. Essa chave
 *     precisa do escopo `user_read`; sem ele o provedor devolve 401 missing_permissions, que é
 *     um problema de PERMISSÃO e não "saldo zerado" — por isso tem mensagem própria.
 *   - Higgsfield (2026-12-09, volta): saldo da ASSINATURA, não da conta de API. Lido pela CLI
 *     `higgsfield account status --json` no host (timer de 5 min,
 *     script próprio, fora deste repositório), que grava pelo comando provedor:higgsfield-saldo.
 *     Leitura com mais de 20 min = timer parado ou CLI deslogada, e aparece como erro.
 *   - MiniMax e Google: sem endpoint de saldo verificado. Aparecem como `ok:false` com aviso
 *     explícito. Exibir número inventado aqui seria pior que admitir que não sabemos.
 *
 * Falha em QUALQUER provedor não derruba os outros: cada item carrega seu próprio ok/erro.
 */
class ProviderCreditController extends Controller
{
    /** Provedores sem endpoint de saldo conhecido — declarados, não silenciados. */
    private const SEM_SALDO = [
        ['id' => 'minimax', 'label' => 'MiniMax'],
        ['id' => 'google', 'label' => 'Google'],
    ];

    /** Chave da última leitura gravada pelo timer da VPS (ver SaldoHiggsfield). */
    public const HIGGSFIELD_CACHE = 'provider:higgsfield:leitura';

    /** Leitura mais velha que isto (min) não vale: o timer roda a cada 5. */
    private const HIGGSFIELD_VALIDADE_MIN = 20;

    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()?->isOperator(), 403);

        if ($request->boolean('refresh')) {
            Cache::forget('provider:balances:v3');
            Cache::forget('provider:heygen:credit:v1');
            Cache::forget('provider:elevenlabs:credit:v2');
        }

        $provedores = Cache::remember('provider:balances:v3', 60, fn () => array_merge(
            [$this->heygen(), $this->higgsfield(), $this->elevenlabs()],
            array_map(fn ($p) => $p + [
                'tipo' => null,
                'saldo' => null,
                'unidade' => null,
                'ok' => false,
                'erro' => 'Este provedor não expõe consulta de saldo — confira direto no painel dele.',
            ], self::SEM_SALDO),
        ));

        // Retrocompat com o contador da sidebar (<ProviderCredit/>), que lê `saldos` como
        // [{provider,balance}] e assume que todo item TEM número: aqui só entram os que deram
        // certo e são contáveis em crédito.
        $saldos = array_values(array_map(
            fn ($p) => ['provider' => $p['label'], 'balance' => (float) $p['saldo']],
            array_filter($provedores, fn ($p) => $p['ok'] && $p['saldo'] !== null),
        ));
        $primeiro = $saldos[0] ?? null;

        return response()->json([
            'ok' => $primeiro !== null,
            'provider' => $primeiro['provider'] ?? null,
            'balance' => $primeiro['balance'] ?? null,
            'saldos' => $saldos,
            'provedores' => $provedores,
        ]);
    }

    /**
     * ElevenLabs é cota de CARACTERES que reseta todo ciclo — o número útil é o que RESTA
     * (limite - usado) mais a data do reset, não um "saldo" abstrato.
     */
    private function elevenlabs(): array
    {
        $base = ['id' => 'elevenlabs', 'label' => 'ElevenLabs', 'tipo' => 'caracteres', 'unidade' => 'caracteres'];

        $key = (string) config('services.elevenlabs.key', '');
        if ($key === '') {
            return $base + ['saldo' => null, 'ok' => false, 'erro' => 'Chave não configurada.'];
        }

        $r = Cache::remember('provider:elevenlabs:credit:v2', 300, function () use ($key) {
            try {
                $resp = Http::withHeaders(['xi-api-key' => $key])->acceptJson()->timeout(5)
                    ->get('https://api.elevenlabs.io/v1/user/subscription');
                if ($resp->status() === 401) {
                    // 401 aqui quase sempre é escopo faltando (`user_read`), não chave inválida —
                    // dizer "sem saldo" mandaria o operador caçar o problema no lugar errado.
                    return ['erro' => 'A chave não tem permissão de leitura de conta (escopo user_read). Habilite no painel do provedor.'];
                }
                if (! $resp->successful()) {
                    return ['erro' => 'Provedor indisponível (HTTP '.$resp->status().').'];
                }
                $limite = $resp->json('character_limit');
                $usado = $resp->json('character_count');
                if (! is_numeric($limite) || ! is_numeric($usado)) {
                    return ['erro' => 'Resposta do provedor sem a cota de caracteres.'];
                }
                $reset = $resp->json('next_character_count_reset_unix');

                return [
                    'limite' => (int) $limite,
                    'usado' => (int) $usado,
                    'saldo' => max(0, (int) $limite - (int) $usado),
                    'plano' => is_string($resp->json('tier')) ? $resp->json('tier') : null,
                    'reset_em' => is_numeric($reset) ? gmdate('c', (int) $reset) : null,
                    'erro' => null,
                ];
            } catch (\Throwable $e) {
                Log::debug('saldo ElevenLabs indisponível', ['erro' => $e->getMessage()]);

                return ['erro' => 'Não foi possível falar com o provedor.'];
            }
        });

        return $base + [
            'saldo' => $r['saldo'] ?? null,
            'limite' => $r['limite'] ?? null,
            'usado' => $r['usado'] ?? null,
            'plano' => $r['plano'] ?? null,
            'reset_em' => $r['reset_em'] ?? null,
            'ok' => ($r['saldo'] ?? null) !== null,
            'erro' => $r['erro'],
        ];
    }

    /**
     * HeyGen usa carteira em USD (GET /v3/users/me → data.wallet.remaining_balance).
     * Verificado ao vivo em 2026-12-10; o endpoint antigo /v2/user/remaining_quota devolve 410.
     */
    private function heygen(): array
    {
        $base = ['id' => 'heygen', 'label' => 'HeyGen', 'tipo' => 'moeda', 'unidade' => 'USD'];

        $key = (string) config('services.heygen.key', '');
        if ($key === '') {
            return $base + ['saldo' => null, 'ok' => false, 'erro' => 'Chave não configurada.'];
        }

        $r = Cache::remember('provider:heygen:credit:v1', 300, function () use ($key) {
            try {
                $resp = Http::withHeaders(['X-Api-Key' => $key])->acceptJson()->timeout(5)
                    ->get('https://api.heygen.com/v3/users/me');
                if (in_array($resp->status(), [401, 403], true)) {
                    return ['erro' => 'Chave inválida ou sem permissão no provedor.'];
                }
                if (! $resp->successful()) {
                    return ['erro' => 'Provedor indisponível (HTTP '.$resp->status().').'];
                }
                $saldo = $resp->json('data.wallet.remaining_balance');
                if (! is_numeric($saldo)) {
                    return ['erro' => 'Resposta do provedor sem saldo de carteira.'];
                }
                $moeda = strtoupper((string) ($resp->json('data.wallet.currency') ?: 'USD'));

                return [
                    'saldo' => round((float) $saldo, 2),
                    'unidade' => $moeda,
                    'erro' => null,
                ];
            } catch (\Throwable $e) {
                Log::debug('saldo HeyGen indisponível', ['erro' => $e->getMessage()]);

                return ['erro' => 'Não foi possível falar com o provedor.'];
            }
        });

        return $base + [
            'unidade' => $r['unidade'] ?? 'USD',
            'saldo' => $r['saldo'] ?? null,
            'ok' => ($r['saldo'] ?? null) !== null,
            'erro' => $r['erro'],
        ];
    }

    /** Saldo da assinatura Higgsfield, da última leitura do timer da VPS. */
    private function higgsfield(): array
    {
        $base = ['id' => 'higgsfield', 'label' => 'Higgsfield', 'tipo' => 'creditos', 'unidade' => 'créditos'];
        $r = Cache::get(self::HIGGSFIELD_CACHE);

        if (! is_array($r)) {
            return $base + ['saldo' => null, 'ok' => false, 'erro' => 'Sem leitura da assinatura: o timer da VPS ainda não rodou.'];
        }

        $idade = isset($r['em']) ? (int) abs(now()->diffInMinutes($r['em'])) : PHP_INT_MAX;
        if ($idade > self::HIGGSFIELD_VALIDADE_MIN) {
            return $base + ['saldo' => null, 'ok' => false, 'erro' => 'Leitura velha: o timer da VPS parou ou a CLI saiu do login.'];
        }

        $saldo = is_numeric($r['saldo'] ?? null) ? (float) $r['saldo'] : null;

        return $base + [
            'saldo' => $saldo,
            'plano' => $r['plano'] ?? null,
            'lido_em' => $r['em'],
            'ok' => $saldo !== null,
            'erro' => $r['erro'] ?? null,
        ];
    }
}
