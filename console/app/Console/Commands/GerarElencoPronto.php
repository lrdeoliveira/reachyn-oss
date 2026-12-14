<?php

namespace App\Console\Commands;

use App\Models\ElencoPronto;
use App\Models\GenModel;
use App\Support\AssetPrompt;
use App\Support\ElencoProntoCatalogo;
use App\Support\EngineClient;
use Illuminate\Console\Command;

/**
 * Sincroniza o elenco pronto com App\Support\ElencoProntoCatalogo e gera a imagem-base (Grok, pela
 * assinatura — sem custo por imagem) de quem ainda não tem. Roda UMA vez por nós, não pelo cliente.
 *   php artisan elenco:gerar                 → gera o que falta
 *   php artisan elenco:gerar --refazer=ana-apresentadora   → refaz uma
 *   php artisan elenco:gerar --so-sincronizar             → só atualiza nome/descrição
 */
class GerarElencoPronto extends Command
{
    protected $signature = 'elenco:gerar {--refazer=* : chave(s) para gerar de novo} {--so-sincronizar}';

    protected $description = 'Sincroniza o elenco pronto e gera as imagens-base que faltam';

    public function handle(): int
    {
        $refazer = (array) $this->option('refazer');
        $chaves = [];
        foreach (ElencoProntoCatalogo::todos() as $ordem => $p) {
            $chaves[] = $p['chave'];
            $e = ElencoPronto::firstOrNew(['chave' => $p['chave']]);
            if ($e->exists && $e->descricao !== $p['descricao'] && ! in_array($p['chave'], $refazer, true)) {
                $this->warn("{$p['chave']}: descrição mudou — a imagem atual é da descrição antiga (use --refazer={$p['chave']}).");
            }
            $e->fill($p + ['ordem' => $ordem, 'ativo' => true])->save();
        }
        // Saiu do catálogo → some da lista (sem apagar: personagem já copiado não depende disto).
        ElencoPronto::whereNotIn('chave', $chaves)->update(['ativo' => false]);
        if ($this->option('so-sincronizar')) {
            return self::SUCCESS;
        }

        $gm = GenModel::where('slug', 'img-grok')->where('is_active', true)->first();
        if (! $gm) {
            $this->error('img-grok inativo no catálogo — nada gerado.');

            return self::FAILURE;
        }
        $falhas = 0;
        foreach (ElencoPronto::where('ativo', true)->orderBy('ordem')->get() as $e) {
            if ($e->base_url && ! in_array($e->chave, $refazer, true)) {
                continue;
            }
            $this->line("gerando {$e->chave}…");
            $res = EngineClient::make(EngineClient::TIMEOUT_ESTUDIO_LOCAL)->post('/v1/image', [
                'prompt' => AssetPrompt::personagem($e->descricao, $e->estilo),
                'aspect' => '3:4', 'style' => $e->estilo,
                'provider' => $gm->provider, 'model' => $gm->provider_model_id,
            ]);
            $url = $res->successful() ? (string) $res->json('url') : '';
            if ($url === '') {
                $falhas++;
                $this->error("{$e->chave}: falhou (HTTP {$res->status()})");

                continue;
            }
            $e->update(['base_url' => $url]);
            $this->info("{$e->chave}: {$url}");
        }

        return $falhas === 0 ? self::SUCCESS : self::FAILURE;
    }
}
