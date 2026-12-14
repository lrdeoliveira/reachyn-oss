<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\LimparGravacaoJob;
use App\Models\Draft;
use App\Services\UsageService;
use App\Support\Audit;
use App\Support\CorteBruto;
use App\Support\EngineClient;
use App\Support\MarcaAtiva;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * ✂️ Acabamento — apoio de servidor para a aba que finaliza vídeo NO NAVEGADOR.
 *
 * Redimensionar, juntar, legendar e pôr texto animado rodam na máquina do cliente (ver
 * `web/lib/acabamento/motor.ts`) e não passam por aqui. O servidor só entra onde o navegador não
 * resolve sozinho: descobrir O QUE foi falado e QUANDO, para a legenda bater com a fala.
 */
class AcabamentoController extends Controller
{
    /** Bucket debitado por transcrição. É texto extraído de áudio, sem geração de mídia. */
    private const BUCKET = 'text';

    public function __construct(private UsageService $usage) {}

    /**
     * POST /api/acabamento/transcrever { videoUrl } → { ok, palavras: [{texto, inicio, fim}] }
     *
     * `videoUrl` tem de ser mídia do NOSSO storage (anti-SSRF): o cliente sobe o vídeo pelo
     * `/api/studio/upload` e manda a URL que recebeu. Cobra antes de transcrever e estorna se o
     * engine falhar ou não devolver palavra nenhuma — ninguém paga por legenda vazia.
     */
    public function transcrever(Request $r): JsonResponse
    {
        $t = MarcaAtiva::obrigatoria($r);

        $url = StudioController::ownMediaUrl((string) $r->input('videoUrl'));
        if ($url === null) {
            return response()->json(['ok' => false, 'error' => 'Envie o vídeo primeiro: só transcrevemos mídia do seu acervo.'], 422);
        }

        $peso = $this->usage->weightFor(self::BUCKET);
        if (! $this->usage->tryConsume($t, self::BUCKET, $peso)) {
            return response()->json(['ok' => false, 'error' => 'Transcrição não está incluída no seu plano (ou o saldo acabou).'], 402);
        }
        $debito = $this->usage->ultimoDebito();

        $palavras = [];
        try {
            $resp = EngineClient::make(300)->post('/v1/transcribe', ['videoUrl' => $url]);
            if ($resp->successful()) {
                $palavras = self::palavras((array) $resp->json('words', []));
            }
        } catch (\Throwable $e) {
            report($e);
        }

        if ($palavras === []) {
            $this->usage->refund($t, self::BUCKET, $peso, null, $debito);

            return response()->json(['ok' => false, 'error' => 'Não consegui transcrever a fala deste vídeo. Você pode digitar a legenda e distribuir pelo tempo.'], 502);
        }

        Audit::log('acabamento.transcrever', ['tenant_id' => $t->id, 'palavras' => count($palavras)]);

        return response()->json(['ok' => true, 'palavras' => $palavras]);
    }

    /**
     * POST /api/acabamento/limpar-gravacao { url, draft_id } → { ok, pendente, removido, retomadas }
     *
     * Corte bruto de uma gravação da Galeria: transcreve (cobra como a transcrição da legenda),
     * planeja o que fica (App\Support\CorteBruto) e enfileira o corte. O vídeo limpo aparece na
     * Galeria, no mesmo rascunho, em alguns minutos. Sem nada para tirar, estorna e avisa.
     */
    public function limparGravacao(Request $r): JsonResponse
    {
        $t = MarcaAtiva::obrigatoria($r);
        $data = $r->validate(['url' => 'required|string|max:1000', 'draft_id' => 'required|integer']);

        $url = StudioController::ownMediaUrl($data['url']);
        $d = Draft::where('tenant_id', $t->id)->find((int) $data['draft_id']);
        $item = $d ? collect((array) ($d->media ?? []))->first(fn ($m) => is_array($m) && ($m['url'] ?? '') === $data['url'] && ($m['kind'] ?? '') === 'video') : null;
        if ($url === null || ! $item) {
            return response()->json(['ok' => false, 'error' => 'Só dá para limpar um vídeo do seu acervo.'], 422);
        }

        $peso = $this->usage->weightFor(self::BUCKET);
        if (! $this->usage->tryConsume($t, self::BUCKET, $peso)) {
            return response()->json(['ok' => false, 'error' => 'Transcrição não está incluída no seu plano (ou o saldo acabou).'], 402);
        }
        $debito = $this->usage->ultimoDebito();

        $palavras = [];
        try {
            $resp = EngineClient::make(300)->post('/v1/transcribe', ['videoUrl' => $url]);
            if ($resp->successful()) {
                $palavras = self::palavras((array) $resp->json('words', []));
            }
        } catch (\Throwable $e) {
            report($e);
        }
        if ($palavras === []) {
            $this->usage->refund($t, self::BUCKET, $peso, null, $debito);

            return response()->json(['ok' => false, 'error' => 'Não consegui ouvir fala neste vídeo. O corte bruto precisa de alguém falando.'], 502);
        }

        // O transcritor não devolve a duração: vale a guardada no item; sem ela, o fim é a última fala.
        $plano = CorteBruto::plano($palavras, (float) ($item['duration'] ?? 0));
        if ($plano === null || $plano['removido'] < CorteBruto::GANHO_MINIMO) {
            $this->usage->refund($t, self::BUCKET, $peso, null, $debito);

            return response()->json(['ok' => false, 'error' => 'Este vídeo já está limpo: não achei pausa longa nem tomada repetida para tirar.'], 422);
        }

        LimparGravacaoJob::dispatch($d->id, $t->id, $url, $plano['trechos']);

        return response()->json(['ok' => true, 'pendente' => true, 'removido' => $plano['removido'], 'retomadas' => $plano['retomadas'], 'trechos' => count($plano['trechos'])]);
    }

    /**
     * Normaliza a lista do engine: descarta item sem texto (o transcritor devolve espaços e
     * marcações como itens próprios) e tempo inválido, e garante fim >= início.
     *
     * @param  array<int, mixed>  $brutas
     * @return list<array{texto: string, inicio: float, fim: float}>
     */
    public static function palavras(array $brutas): array
    {
        $saida = [];
        foreach ($brutas as $w) {
            if (! is_array($w)) {
                continue;
            }
            $texto = trim((string) ($w['text'] ?? ''));
            $inicio = (float) ($w['start'] ?? -1);
            $fim = (float) ($w['end'] ?? -1);
            if ($texto === '' || $inicio < 0) {
                continue;
            }
            $saida[] = ['texto' => $texto, 'inicio' => round($inicio, 3), 'fim' => round(max($fim, $inicio), 3)];
        }

        return $saida;
    }
}
