<?php

namespace App\Support;

use App\Models\Draft;

/**
 * 🧭 ESTEIRA — a etapa em que cada rascunho está, e o que falta para ele ir ao ar.
 *
 * POR QUE EXISTE: o rascunho corrente vivia só no localStorage do navegador e não havia como
 * listar os outros. O trabalho em andamento era invisível: não dava pra responder "o que está
 * parado em quê" nem reabrir uma peça de ontem. A coluna `status` também não ajudava — só
 * conhecia 'rascunho' e 'publicado', e 'publicado' era gravado mesmo com todas as redes falhando.
 *
 * COMO: a etapa é DERIVADA do que o rascunho já tem (pesquisa, texto, mídia, estado da
 * publicação). Nenhuma tela escreve a etapa — ela é calculada aqui, num lugar só, então não
 * existe o caso "a tela diz uma coisa e o dado diz outra". É também por isso que não há
 * migration: nada novo é persistido.
 *
 * Ordem das etapas = ordem da esteira (da ideia ao ar). `parcial` e `falhou` são desfechos
 * que pedem ação, e por isso têm próximo passo próprio.
 */
class Esteira
{
    public const IDEIA = 'ideia';

    public const PESQUISADO = 'pesquisado';

    public const PRODUCAO = 'producao';

    public const PRONTO = 'pronto';

    public const AGENDADO = 'agendado';

    public const PUBLICANDO = 'publicando';

    public const PUBLICADO = 'publicado';

    public const PARCIAL = 'parcial';

    public const FALHOU = 'falhou';

    /** Etapas na ordem da esteira, com o rótulo que a tela mostra. */
    public const ETAPAS = [
        self::IDEIA => 'Ideia',
        self::PESQUISADO => 'Pesquisado',
        self::PRODUCAO => 'Em produção',
        self::PRONTO => 'Pronto para publicar',
        self::AGENDADO => 'Agendado',
        self::PUBLICANDO => 'Publicando',
        self::PARCIAL => 'Publicado em parte',
        self::FALHOU => 'Não publicou',
        self::PUBLICADO => 'Publicado',
    ];

    /**
     * Desfecho de uma rodada de publicação a partir dos resultados por rede.
     *
     * Mesma régua do arquivo de publicações (Publication::record): todas ok = publicado,
     * algumas = parcial, nenhuma = falhou. Rodada sem resultado nenhum (nenhuma rede elegível)
     * conta como falha — nada foi ao ar.
     *
     * @param  array<int,array<string,mixed>>  $results
     */
    public static function desfecho(array $results): string
    {
        $total = count($results);
        $ok = count(array_filter($results, fn ($r) => ! empty($r['ok'])));
        if ($ok === 0) {
            return self::FALHOU;
        }

        return $ok === $total ? self::PUBLICADO : self::PARCIAL;
    }

    /**
     * O que o rascunho já tem.
     *
     * Mídia conta só a PEÇA FINAL: clipe/imagem de cena (campo `scene`) é intermediário e áudio
     * solto não é post — os mesmos critérios que o PublishService usa pra decidir o que anexa.
     *
     * `estudio` = a peça nasceu num estúdio (vídeo/história, carrossel, filme) e tem trabalho lá
     * dentro, mesmo sem mídia final. Sem isso ela passava por "Ideia" vazia — e não é: tem
     * roteiro, cenas ou slides em andamento.
     *
     * @return array{pesquisa:bool,texto:bool,midia:bool,estudio:bool}
     */
    public static function tem(Draft $d): array
    {
        $research = is_array($d->research) ? $d->research : [];
        $pesquisa = trim((string) ($research['summary'] ?? $research['brief'] ?? $research['answer'] ?? '')) !== ''
            || ! empty($research['results']);

        $texto = self::redesComTexto($d) !== [];

        $midia = trim((string) $d->video_url) !== '' || trim((string) $d->image_url) !== '';
        foreach ((is_array($d->media) ? $d->media : []) as $m) {
            $kind = (string) ($m['kind'] ?? '');
            if (in_array($kind, ['image', 'video'], true) && empty($m['scene']) && ! empty($m['url'])) {
                $midia = true;
                break;
            }
        }

        return ['pesquisa' => $pesquisa, 'texto' => $texto, 'midia' => $midia, 'estudio' => self::estudio($d) !== null];
    }

    /**
     * Estúdio em que a peça tem trabalho: 'story' (vídeo/história), 'carousel' ou 'film'.
     *
     * A lista da esteira não carrega essas colunas (são os maiores JSONs do rascunho); ela
     * manda só um indicador `tem_<coluna>`. Fora da lista, lê a coluna de verdade.
     */
    public static function estudio(Draft $d): ?string
    {
        $attrs = $d->getAttributes();
        foreach (['story', 'carousel', 'film'] as $col) {
            $tem = array_key_exists('tem_'.$col, $attrs)
                ? (bool) $attrs['tem_'.$col]
                : ! empty($d->getAttribute($col));
            if ($tem) {
                return $col;
            }
        }

        return null;
    }

    /**
     * Redes que já têm texto (blog foi descontinuado como rede e não conta).
     *
     * @return array<int,string>
     */
    public static function redesComTexto(Draft $d): array
    {
        $redes = [];
        foreach ((is_array($d->texts) ? $d->texts : []) as $rede => $texto) {
            if ($rede !== 'blog' && is_string($texto) && trim($texto) !== '') {
                $redes[] = (string) $rede;
            }
        }

        return $redes;
    }

    /** Etapa atual do rascunho. */
    public static function etapa(Draft $d): string
    {
        $publish = is_array($d->publish) ? $d->publish : [];
        $state = (string) ($publish['state'] ?? '');

        if ($state === 'running') {
            return self::PUBLICANDO;
        }
        if ($state === 'scheduled') {
            return self::AGENDADO;
        }
        if ($state === 'failed') {
            return self::FALHOU; // o job morreu antes de terminar (exceção)
        }
        if ($state === 'done') {
            // Os RESULTADOS mandam, não a coluna `status`: até 2026-11-29 o job gravava
            // 'publicado' em qualquer desfecho, então rascunho antigo com todas as redes
            // falhando ainda carrega esse rótulo.
            return self::desfecho(is_array($publish['results'] ?? null) ? $publish['results'] : []);
        }
        if (in_array($d->status, [self::PUBLICADO, self::PARCIAL], true)) {
            return (string) $d->status; // publicado por caminho que não deixa `publish` (legado)
        }

        $tem = self::tem($d);
        if ($tem['texto'] && $tem['midia']) {
            return self::PRONTO;
        }
        if ($tem['texto'] || $tem['midia'] || $tem['estudio']) {
            return self::PRODUCAO;
        }

        return $tem['pesquisa'] ? self::PESQUISADO : self::IDEIA;
    }

    /**
     * O próximo passo da peça: o que fazer e em qual aba.
     *
     * @param  array{pesquisa:bool,texto:bool,midia:bool,estudio?:bool}  $tem
     * @param  string|null  $estudio  estúdio da peça (ver estudio()), quando houver
     * @return array{acao:string,href:string}
     */
    public static function proximo(string $etapa, array $tem, ?string $estudio = null): array
    {
        return match ($etapa) {
            self::IDEIA => ['acao' => 'Pesquisar o tema', 'href' => '/'],
            self::PESQUISADO => ['acao' => 'Escrever os textos', 'href' => '/editar'],
            self::PRODUCAO => match (true) {
                $tem['texto'] && ! $tem['midia'] && $estudio === 'story' => ['acao' => 'Terminar o vídeo', 'href' => '/video'],
                $tem['texto'] => ['acao' => 'Gerar a mídia', 'href' => '/midia'],
                $tem['midia'] => ['acao' => 'Escrever os textos', 'href' => '/editar'],
                // Só trabalho de estúdio, sem mídia final: o próximo passo é terminar lá.
                $estudio === 'story' => ['acao' => 'Terminar o vídeo', 'href' => '/video'],
                $estudio === 'carousel' => ['acao' => 'Terminar o carrossel', 'href' => '/midia'],
                default => ['acao' => 'Gerar a mídia', 'href' => '/midia'],
            },
            self::PRONTO => ['acao' => 'Publicar ou agendar', 'href' => '/publicar'],
            self::AGENDADO => ['acao' => 'Ver o agendamento', 'href' => '/publicar'],
            self::PUBLICANDO => ['acao' => 'Acompanhar', 'href' => '/publicar'],
            self::PARCIAL, self::FALHOU => ['acao' => 'Tentar de novo as redes que falharam', 'href' => '/publicar'],
            default => ['acao' => 'Ver o que foi ao ar', 'href' => '/publicacoes'],
        };
    }

    /**
     * Linha do rascunho na esteira (o que a tela lista).
     *
     * @return array<string,mixed>
     */
    public static function linha(Draft $d): array
    {
        $tem = self::tem($d);
        $etapa = self::etapa($d);
        $publish = is_array($d->publish) ? $d->publish : [];

        $redes = [];
        foreach ((is_array($publish['results'] ?? null) ? $publish['results'] : []) as $r) {
            $redes[] = [
                'platform' => (string) ($r['platform'] ?? ''),
                'ok' => ! empty($r['ok']),
                'detail' => isset($r['detail']) ? mb_substr((string) $r['detail'], 0, 200) : null,
            ];
        }

        return [
            'id' => $d->id,
            'keyword' => (string) $d->keyword,
            'etapa' => $etapa,
            'rotulo' => self::ETAPAS[$etapa] ?? $etapa,
            'tem' => $tem,
            'proximo' => self::proximo($etapa, $tem, self::estudio($d)),
            'redes_com_texto' => self::redesComTexto($d),
            'resultado' => $redes,
            'capa' => self::capa($d),
            'scheduled_at' => $d->scheduled_at?->toIso8601String(),
            'updated_at' => $d->updated_at?->toIso8601String(),
        ];
    }

    /** Imagem que representa a peça na lista (a mais recente; vídeo não vira miniatura aqui). */
    private static function capa(Draft $d): ?string
    {
        $capa = null;
        foreach ((is_array($d->media) ? $d->media : []) as $m) {
            if (($m['kind'] ?? '') === 'image' && empty($m['scene']) && ! empty($m['url'])) {
                $capa = (string) $m['url'];
            }
        }

        return $capa ?? (trim((string) $d->image_url) !== '' ? (string) $d->image_url : null);
    }
}
