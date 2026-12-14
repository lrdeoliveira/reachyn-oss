<?php

namespace App\Services;

use App\Http\Controllers\Api\StudioController;
use App\Models\Approval;
use App\Models\Draft;
use App\Support\SinalDeUso;
use App\Support\TituloScore;
use App\Support\ValidaPublicacao;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Publica uma aprovação nas contas conectadas do tenant (via Zernio).
 * Substitui o passo de publish do flow Windmill — agora nativo no console.
 */
class PublishService
{
    public function __construct(private ZernioService $zernio) {}

    /** Converte uma imagem WEBP do NOSSO storage para JPEG (Instagram só aceita JPG/PNG) e
     *  devolve a URL nova; qualquer outra imagem (ou falha) devolve a URL original. Detecção por
     *  MAGIC BYTES (RIFF….WEBP), não por extensão — o storage tem webp gravado como .jpg (o
     *  Persist usa a extensão do bucket, não o formato real). Requer GD com webp (Dockerfile). */
    public static function imageUrlToJpeg(string $url, bool $alsoGif = false): string
    {
        try {
            if (! StudioController::isOwnMediaUrl($url)) {
                return $url; // só converte mídia NOSSA (anti-SSRF)
            }
            $raw = Http::timeout(30)->get($url)->body();
            $isWebp = $raw !== '' && strlen($raw) >= 16 && substr($raw, 0, 4) === 'RIFF' && substr($raw, 8, 4) === 'WEBP';
            // GIF (magic GIF87a/GIF89a): o Instagram rejeita ("only JPG and PNG") — quando
            // $alsoGif, achata o 1º frame em JPEG (GD lê gif; animação se perde, mas publica).
            $isGif = $alsoGif && $raw !== '' && strlen($raw) >= 6 && substr($raw, 0, 4) === 'GIF8';
            if (! $isWebp && ! $isGif) {
                return $url; // formato já aceito — segue como está
            }
            if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
                return $url; // GD indisponível — melhor publicar a original que quebrar
            }
            $im = @imagecreatefromstring($raw);
            if (! $im) {
                return $url;
            }
            // Achata transparência em fundo branco (JPEG não tem alpha).
            $w = imagesx($im);
            $h = imagesy($im);
            $flat = imagecreatetruecolor($w, $h);
            imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $im, 0, 0, 0, 0, $w, $h);
            ob_start();
            imagejpeg($flat, null, 90);
            $jpg = (string) ob_get_clean();
            imagedestroy($im);
            imagedestroy($flat);
            if ($jpg === '') {
                return $url;
            }
            $name = 'reachyn/publish/jpg_'.(int) (microtime(true) * 1000).'-'.bin2hex(random_bytes(3)).'.jpg';
            Storage::disk('media')->put($name, $jpg, 'public');

            return Storage::disk('media')->url($name);
        } catch (\Throwable) {
            return $url; // conversão é best-effort — nunca derruba a publicação
        }
    }

    /** Normaliza a MÍDIA de um post pra publicação: imagens webp → JPEG (Instagram/TikTok só
     *  aceitam JPG/PNG). Vídeos passam direto. Usada nos DOIS caminhos (publicar + repostar). */
    public static function normalizeMediaForPublish(array $media): array
    {
        return array_map(function ($m) {
            if (($m['type'] ?? '') === 'image' && ! empty($m['url'])) {
                $m['url'] = self::imageUrlToJpeg((string) $m['url']);
            }

            return $m;
        }, $media);
    }

    /** Ajustes POR REDE na mídia já normalizada. Instagram: GIF → JPEG do 1º frame (a rede só
     *  aceita JPG/PNG; incidente publicação #19, 2026-07-11 — o GIF derrubava a rede inteira e
     *  o post saía "parcial"). Outras redes que aceitam GIF (TikTok) seguem com o original. */
    public static function mediaForPlatform(string $platform, array $media): array
    {
        if ($platform !== 'instagram') {
            return $media;
        }

        return array_map(function ($m) {
            if (($m['type'] ?? '') === 'image' && ! empty($m['url'])) {
                $m['url'] = self::imageUrlToJpeg((string) $m['url'], alsoGif: true);
                $m['url'] = self::imageUrlToInstagramAspect($m['url']);
            }

            return $m;
        }, $media);
    }

    /** Proporções que o feed do Instagram aceita numa IMAGEM: de 4:5 (0,8) a 1.91:1. */
    private const IG_MIN_RATIO = 0.75;

    private const IG_MAX_RATIO = 1.91;

    /**
     * Tela de destino pra encaixar uma imagem w×h no feed do Instagram, ou null se já cabe.
     *
     * A imagem é CENTRALIZADA com barras (letterbox/pillarbox) — nunca cortada. É a mesma escolha
     * do `padFit` da montagem: com barra o enquadramento errado fica VISÍVEL; com corte, o topo da
     * cena some em silêncio. Vertical 9:16 (0,5625) vira 4:5, que é o mais alto que o feed aceita.
     *
     * @return array{0:int,1:int}|null [larguraFinal, alturaFinal]
     */
    public static function instagramCanvas(int $w, int $h): ?array
    {
        if ($w <= 0 || $h <= 0) {
            return null;
        }
        $ratio = $w / $h;
        if ($ratio >= self::IG_MIN_RATIO && $ratio <= self::IG_MAX_RATIO) {
            return null; // já cabe — não mexe
        }
        if ($ratio < self::IG_MIN_RATIO) {
            return [(int) ceil($h * 0.8), $h]; // alta demais → alarga pra 4:5 (barras nas laterais)
        }

        return [$w, (int) ceil($w / self::IG_MAX_RATIO)]; // larga demais → barras em cima/embaixo
    }

    /**
     * Reenquadra a imagem pro feed do Instagram quando a proporção está fora da faixa aceita.
     *
     * 🐛 Sem isso, o publish morria com o 400 cru do provedor — "Aspect ratio 0.56:1 is outside
     * Instagram's allowed range (0.75 to 1.91)" — em TODO vídeo/história vertical (9:16 = 0,5625),
     * que é o formato padrão do produto. O erro chegava ao operador como texto de API.
     *
     * Best-effort igual ao imageUrlToJpeg: qualquer tropeço devolve a URL original (melhor tentar
     * publicar o que veio do que derrubar a rede inteira).
     */
    public static function imageUrlToInstagramAspect(string $url): string
    {
        try {
            if (! StudioController::isOwnMediaUrl($url)) {
                return $url; // só mexe em mídia NOSSA (anti-SSRF)
            }
            if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
                return $url; // GD indisponível — publica a original
            }
            $raw = Http::timeout(30)->get($url)->body();
            if ($raw === '' || ! ($dim = @getimagesizefromstring($raw))) {
                return $url;
            }
            $canvas = self::instagramCanvas((int) $dim[0], (int) $dim[1]);
            if ($canvas === null) {
                return $url; // proporção já aceita
            }
            [$novoW, $novoH] = $canvas;
            $im = @imagecreatefromstring($raw);
            if (! $im) {
                return $url;
            }
            $w = imagesx($im);
            $h = imagesy($im);
            $tela = imagecreatetruecolor($novoW, $novoH);
            imagefill($tela, 0, 0, imagecolorallocate($tela, 0, 0, 0)); // barras pretas (cinema)
            imagecopy($tela, $im, (int) (($novoW - $w) / 2), (int) (($novoH - $h) / 2), 0, 0, $w, $h);
            ob_start();
            imagejpeg($tela, null, 90);
            $jpg = (string) ob_get_clean();
            // sem imagedestroy(): deprecado no PHP 8.5 (sem efeito desde o 8.0 — o GC cuida)
            if ($jpg === '') {
                return $url;
            }
            $name = 'reachyn/publish/ig_'.(int) (microtime(true) * 1000).'-'.bin2hex(random_bytes(3)).'.jpg';
            Storage::disk('media')->put($name, $jpg, 'public');

            return Storage::disk('media')->url($name);
        } catch (\Throwable) {
            return $url;
        }
    }

    /** Título de FOTO-POST do TikTok: a rede usa o texto como título do slideshow, teto 90 chars.
     *  Usa a 1ª linha se couber; senão corta em fronteira de palavra + "…". Nunca estoura. */
    /**
     * FORMATO do post no Reddit. Não é preferência de estilo: no Reddit um post é de UM tipo só,
     * e os dois tipos possíveis aqui perdem coisas diferentes.
     *
     *  - TEXTO (self post): o corpo inteiro é publicado (até 40.000 caracteres), mas a imagem NÃO
     *    entra embutida. O Reddit só renderiza imagem inline em selftext quando ela é hospedada
     *    por ele, via richtext — Markdown `![](url)` para URL externa não vira imagem, vira texto
     *    solto. Por isso a imagem sai como LINK clicável, que é o que o Reddit de fato entrega.
     *  - IMAGEM (post nativo): a foto aparece grande no feed, e o texto vira só o TÍTULO. O corpo
     *    não existe nesse tipo de post — é o que já custou uma peça publicada muda.
     *
     * Não há terceira opção: o provedor não expõe primeiro-comentário para o Reddit (só Facebook
     * e Instagram têm `firstComment`), então "imagem no post + texto no comentário" não é possível
     * por aqui.
     *
     * ⚠️ O DEFAULT é IMAGEM, e isso não é gosto: é o comportamento que a peça já tinha antes de
     * 2026-08-04 — post de imagem nativo, foto aparecendo no feed. Em 04/08 eu troquei o default
     * pra TEXTO tentando salvar o corpo, e o efeito colateral foi tirar do ar a única coisa que
     * funcionava: a imagem virou link. Mudança de default é mudança de produto; quando um dos dois
     * lados já estava entregando, o default fica onde estava e o outro vira opt-in.
     *
     * Peça SEM mídia não passa por aqui de forma relevante: sem imagem o post já é self por
     * natureza e o corpo inteiro é publicado, qualquer que seja o formato escolhido.
     */
    public const REDDIT_TEXTO = 'texto';

    public const REDDIT_IMAGEM = 'imagem';

    /** Formatos aceitos (allowlist — o valor vem do cliente). */
    public static function redditFormato(mixed $valor): string
    {
        return $valor === self::REDDIT_TEXTO ? self::REDDIT_TEXTO : self::REDDIT_IMAGEM;
    }

    /**
     * ALVO do Reddit → o `subreddit` que a API espera.
     *
     * O cliente escolhe entre publicar numa COMUNIDADE (`r/exemplo`) ou no PRÓPRIO PERFIL
     * (`u/exemplo`). No protocolo do Reddit os dois são o mesmo campo: o perfil é um
     * "subreddit" chamado `u_<usuário>`. Quem digita "u/exemplo" quer o perfil; quem digita
     * "exemplo" ou "r/exemplo" quer a comunidade.
     *
     * Sem prefixo = comunidade, porque é o caso comum e o que a tela sempre significou.
     */
    public static function redditSubreddit(string $alvo): string
    {
        $alvo = ltrim(trim($alvo), '/');
        if (preg_match('#^u/(.+)$#i', $alvo, $m)) {
            return 'u_'.$m[1];
        }

        return preg_match('#^r/(.+)$#i', $alvo, $m) ? $m[1] : $alvo;
    }

    /**
     * `platformSpecificData` do Reddit: onde publicar, com que título e em que FORMATO.
     *
     * A regra que faltava (doc do provedor, conferida em 2026-08-04): num post de IMAGEM o Reddit
     * usa o `content` como TÍTULO e **não existe corpo** — foi por isso que a peça saiu como foto
     * muda, com o texto inteiro descartado em silêncio. `forceSelf` força um post de TEXTO mesmo
     * com mídia anexada, e aí o corpo (até 40.000 caracteres) é publicado.
     *
     * Escolha: quando existe corpo além do título, o TEXTO ganha — é o que o cliente escreveu e o
     * que ele foi conferir depois. A imagem não some junto: vai anexada no fim do corpo em
     * Markdown (ver redditContent). Quando o texto é só uma linha, não há corpo a perder e o post
     * de imagem continua sendo o melhor formato.
     */
    public static function redditPlatformData(string $alvo, string $content, bool $temMidia, string $formato = self::REDDIT_IMAGEM, string $tituloEscolhido = ''): array
    {
        // Título escrito pelo cliente ganha do derivado. No formato IMAGEM o título é o ÚNICO
        // texto que acompanha a foto, e são 300 caracteres — espaço pra mensagem inteira, não só
        // pra chamada. Vazio = a 1ª linha útil do texto da rede, como sempre foi.
        $titulo = trim($tituloEscolhido) !== '' ? self::redditTitle($tituloEscolhido) : self::redditTitle($content);
        $data = ['subreddit' => self::redditSubreddit($alvo), 'title' => $titulo];
        if ($temMidia && $formato === self::REDDIT_TEXTO && self::redditBody($content) !== '') {
            $data['forceSelf'] = true;
        }

        return $data;
    }

    /**
     * 🖼️→🎞️ Converte a IMAGEM da peça num clipe curto pra publicar no Reddit como **videogif**.
     *
     * Por que isto existe: o provedor faz upload NATIVO só de VÍDEO. Imagem — mesmo hospedada no
     * storage dele — vira link externo, e o post fica apontando pro nosso S3 (medido em 4 testes
     * reais, 2026-08-04). Com `videogif: true` o mesmo upload nativo é submetido com o "kind" de
     * GIF: o Reddit exibe em LOOP SILENCIOSO, sem controles de player — cara de imagem,
     * comportamento de GIF, e o arquivo passa a viver no `v.redd.it`.
     *
     * `aspect: auto` é obrigatório aqui: o modo normal do camclip corta a arte pra forçar 9:16.
     * `move: static` aplica um micro-zoom de 3% — sem ele o loop lê como imagem travada.
     *
     * Custo ZERO (ffmpeg local, sem IA) e best-effort: qualquer tropeço devolve null e a peça
     * publica como imagem normal, que é o comportamento de antes.
     */
    public function redditVideogif(string $imageUrl): ?string
    {
        try {
            $r = Http::baseUrl(rtrim((string) config('services.ffmpeg.url'), '/'))
                ->withHeaders(['X-Service-Token' => (string) config('services.ffmpeg.token')])
                ->timeout(180)
                ->post('/camclip', [
                    'image_url' => $imageUrl,
                    'move' => 'static',
                    'duration' => 3,
                    'aspect' => 'auto',
                ]);
            $url = $r->successful() ? (string) $r->json('url') : '';

            return $url !== '' ? $url : null;
        } catch (\Throwable $e) {
            Log::warning('Reddit videogif: conversão falhou — publica como imagem', ['erro' => $e->getMessage()]);

            return null;
        }
    }

    /** Corpo do post (tudo depois da 1ª linha útil, que virou título). Vazio = post só de título. */
    public static function redditBody(string $content): string
    {
        $linhas = preg_split('/\r?\n/', trim($content)) ?: [];
        $achouTitulo = false;
        $corpo = [];
        foreach ($linhas as $l) {
            if (! $achouTitulo) {
                // Mesma varredura do redditTitle: a 1ª linha com texto de verdade é o título.
                $limpa = trim(preg_replace('/[*_`~]+/u', '', (string) preg_replace('/^\s*(?:#{1,6}|>|[-*+]|\d+\.)\s*/u', '', (string) $l)) ?? '');
                if ($limpa !== '') {
                    $achouTitulo = true;
                }

                continue;
            }
            $corpo[] = $l;
        }

        return trim(implode("\n", $corpo));
    }

    /**
     * `content` do Reddit: título + corpo, com a mídia citada ao final quando o post é self.
     *
     * ⚠️ A URL vai CRUA, não em Markdown de imagem. `![Imagem](url)` foi a primeira tentativa e
     * não funciona: o Reddit não embute imagem externa em selftext — o markdown some e o leitor
     * fica sem nada. URL crua o Reddit auto-linka, então vira um link que abre a imagem. É menos
     * do que se queria e é o máximo que o formato permite; quem quer a foto no feed escolhe o
     * formato IMAGEM.
     */
    public static function redditContent(string $content, array $mediaItems, bool $forceSelf): string
    {
        if (! $forceSelf || $mediaItems === []) {
            return $content;
        }
        $links = [];
        foreach ($mediaItems as $m) {
            $url = (string) ($m['url'] ?? '');
            if ($url === '') {
                continue;
            }
            $links[] = (($m['type'] ?? 'image') === 'video' ? '🎬 Vídeo: ' : '🖼️ Imagem: ').$url;
        }

        return $links === [] ? $content : rtrim($content)."\n\n".implode("\n", $links);
    }

    /**
     * TÍTULO do post no Reddit — a linha que o leitor vê na timeline.
     *
     * Por que existe: no Reddit o título é obrigatório e, num post de imagem, é o ÚNICO texto que
     * aparece. Os textos da rede vêm em Markdown do gerador (a publicação 24 começava com
     * "## O impacto da IA…"), então a marcação tem que cair — senão o "##" vai literal pro título.
     * Teto de 300 é o limite duro da API do Reddit; acima disso o post é recusado.
     *
     * O corpo (`content`) continua indo no mesmo pedido: quando o post é de TEXTO, o provedor o
     * usa como selftext; quando é de imagem, o Reddit não tem onde pôr corpo — e aí o título ser
     * a primeira frase de verdade é o que salva a peça de virar uma foto muda.
     */
    public static function redditTitle(string $text, string $fallback = ''): string
    {
        $linha = '';
        foreach (preg_split('/\r?\n/', trim($text)) ?: [] as $l) {
            // Tira marcação de bloco (#, >, -, *, 1.) e ênfase inline (**, __, *, _, `).
            $l = trim(preg_replace('/^\s*(?:#{1,6}|>|[-*+]|\d+\.)\s*/u', '', (string) $l) ?? '');
            $l = trim(preg_replace('/[*_`~]+/u', '', $l) ?? '');
            if ($l !== '') {
                $linha = $l;
                break;
            }
        }
        if ($linha === '') {
            $linha = trim($fallback) ?: 'Publicação';
        }
        if (mb_strlen($linha) <= 300) {
            return $linha;
        }
        $cut = mb_substr($linha, 0, 299);
        if (($sp = mb_strrpos($cut, ' ')) !== false && $sp > 120) {
            $cut = mb_substr($cut, 0, $sp);
        }

        return rtrim($cut, ' ,;:-–—').'…';
    }

    public static function tiktokPhotoTitle(string $text): string
    {
        $line = trim((string) preg_split('/\r?\n/', trim($text))[0]);
        if ($line === '') {
            $line = trim($text);
        }
        if (mb_strlen($line) <= 90) {
            return $line;
        }
        $cut = mb_substr($line, 0, 89);
        if (($sp = mb_strrpos($cut, ' ')) !== false && $sp > 40) {
            $cut = mb_substr($cut, 0, $sp);
        }

        return rtrim($cut, ' ,;:-–—').'…';
    }

    /**
     * @return array<int,array{ok:bool,id?:string,detail?:string}> resultados por conta
     */
    /**
     * 🤖 AVISO DE CONTEÚDO GERADO POR IA (plano Physia/Antares U6, 2026-12-10). Até aqui o Reachyn
     * publicava mídia gerada por IA sem declarar — risco de punição da rede para o cliente.
     * Campos conferidos na documentação do Zernio (docs.zernio.com, llms-full.txt, 2026-12-10),
     * todos dentro de platformSpecificData:
     *   youtube   containsSyntheticMedia  (só vídeo)
     *   instagram isAiGenerated           (imagem e vídeo; só na criação)
     *   facebook  isAiGenerated           (só vídeo; foto publica sem o selo e gera warning)
     *   pinterest isAiGenerated           (selo AI_MODIFIED)
     *   twitter   madeWithAi              (mídia, não texto)
     *   tiktok    video_made_with_ai      (só vídeo; foto-post recusa `true`)
     * Threads, LinkedIn e Reddit não têm campo: nada é enviado.
     *
     * @return array<string,bool>
     */
    public static function avisoIa(string $platform, bool $video): array
    {
        return match ($platform) {
            'youtube' => $video ? ['containsSyntheticMedia' => true] : [],
            'instagram', 'pinterest' => ['isAiGenerated' => true],
            'facebook' => $video ? ['isAiGenerated' => true] : [],
            'twitter' => ['madeWithAi' => true],
            'tiktok' => $video ? ['video_made_with_ai' => true] : [],
            default => [],
        };
    }

    /**
     * A mídia saiu de IA? Peça gerada no Reachyn tem `model` ou não tem `origin=upload`. Upload do
     * próprio cliente, sem modelo, é dele (foto, gravação) e não leva o selo. Na dúvida declara:
     * selo a mais custa pouco; selo a menos é a infração.
     *
     * @param  array<int,array<string,mixed>>  $itens
     */
    public static function midiaDeIa(array $itens): bool
    {
        foreach ($itens as $m) {
            if (trim((string) ($m['model'] ?? '')) !== '' || ($m['origin'] ?? '') !== 'upload') {
                return true;
            }
        }

        return false;
    }

    public function publishApproval(Approval $a): array
    {
        $accounts = $this->zernio->listAccounts($a->tenant?->zernio_profile_id);

        $media = [];
        if ($a->image_url) {
            $media[] = ['type' => 'image', 'url' => $a->image_url];
        }
        if ($a->video_url) {
            $media[] = ['type' => 'video', 'url' => $a->video_url];
        }

        $target = $a->meta['platform'] ?? null; // se a peça é de 1 plataforma específica
        // Seleção de REDES escolhida no envio (aba "Subir e publicar"): meta.platforms (array).
        // Presente e não-vazia = publica SÓ nessas redes; ausente = todas (retrocompat).
        $selected = is_array($a->meta['platforms'] ?? null) && ($a->meta['platforms'] ?? []) !== []
            ? $a->meta['platforms'] : null;
        // 👽 Alvo/formato/título do Reddit escolhidos no envio — mesma tradução r/ u/ do fluxo
        // de rascunho (ver redditPlatformData/redditSubreddit).
        $subreddit = trim((string) ($a->meta['reddit_subreddit'] ?? ''));
        $redditFormato = self::redditFormato($a->meta['reddit_formato'] ?? null);
        $redditTitulo = trim((string) ($a->meta['reddit_title'] ?? ''));

        $results = [];
        foreach ($accounts as $acc) {
            $platform = (string) ($acc['platform'] ?? '');
            if ($target && $platform !== $target) {
                continue;
            }
            if ($selected !== null && ! in_array($platform, $selected, true)) {
                continue; // rede fora da seleção do envio
            }
            $accMedia = self::mediaForPlatform($platform, self::normalizeMediaForPublish($media));
            $platformData = [];
            // 🤖 Aqui a mídia foi ENVIADA pelo cliente (Subir e publicar): só ele sabe se é de IA,
            // então o selo vai só quando marcado no envio (meta.ai_label).
            if (($a->meta['ai_label'] ?? false) && $accMedia !== []) {
                $platformData += self::avisoIa($platform, ($accMedia[0]['type'] ?? '') === 'video');
            }
            $content = (string) $a->preview_text;
            if ($platform === 'reddit') {
                $platformData = self::redditPlatformData($subreddit, $content, $accMedia !== [], $redditFormato, $redditTitulo);
                // Post self forçado: a mídia não sobe como nativa, então vai no corpo em Markdown.
                $content = self::redditContent($content, $accMedia, (bool) ($platformData['forceSelf'] ?? false));
            }
            $res = $this->zernio->createPost(
                $platform,
                $acc['_id'],
                $content,
                $a->keyword ?: null,
                $accMedia,
                true,
                $platformData,
            );
            // 👽 REDDIT, formato IMAGEM: o corpo vai no PRIMEIRO COMENTÁRIO (post de imagem só
            // tem título) — mesmo costume do fluxo de rascunho, best-effort.
            if ($platform === 'reddit' && ($res['ok'] ?? false) && ! empty($res['id'])) {
                $res = array_merge($res, $this->redditPrimeiroComentario(
                    (string) $res['id'], (string) $acc['_id'], (string) $a->preview_text, $platformData, $accMedia
                ));
            }
            $results[] = $res;
        }

        return $results;
    }

    /**
     * ♻️ REGISTRO DO QUE JÁ FOI AO AR — `publish.done`, uma entrada por DESTINO (perfil + rede).
     *
     * POR QUE EXISTE: publicar de novo um rascunho repetia o post em TODAS as redes, inclusive
     * nas que já tinham dado certo. O caso comum é o desfecho parcial: Instagram ok, LinkedIn
     * falhou, o cliente clica em publicar de novo pra recuperar o LinkedIn — e o Instagram
     * ganhava um post duplicado, que não dá pra despublicar da cabeça de quem viu.
     *
     * CHAVE (2026-12-13): `id:<id do perfil>|<rede>`. Até então era `<nome do perfil>|<rede>`, e
     * renomear o perfil fazia a nova tentativa não reconhecer a publicação anterior (post em
     * duplicata). O id não muda. Registro ANTIGO (chave por nome) continua valendo: ver `acharFeito`.
     *
     * Rascunho publicado ANTES deste registro existir não tem `done`; aí ele é reconstruído dos
     * resultados da última rodada (rede ok com id de post), que é a única memória disponível.
     *
     * @return array<string,array{id?:string|null,url?:string|null,at?:string|null,profile_id?:int|null,profile?:string|null,platform?:string}>
     */
    public static function feitos(Draft $d): array
    {
        $publish = is_array($d->publish) ? $d->publish : [];
        if (is_array($publish['done'] ?? null)) {
            return $publish['done'];
        }
        $feitos = [];
        foreach ((is_array($publish['results'] ?? null) ? $publish['results'] : []) as $r) {
            if (empty($r['ok']) || empty($r['id']) || empty($r['platform'])) {
                continue;
            }
            $perfilId = isset($r['profile_id']) ? (int) $r['profile_id'] : null;
            $nome = (string) ($r['profile'] ?? 'perfil');
            $feitos[self::chaveFeito($perfilId, $nome, (string) $r['platform'])] = [
                'id' => (string) $r['id'],
                'url' => $r['url'] ?? null,
                'at' => $publish['finished_at'] ?? null,
                'profile_id' => $perfilId,
                'profile' => $nome,
                'platform' => (string) $r['platform'],
            ];
        }

        return $feitos;
    }

    /**
     * Chave do registro: o mesmo post em dois perfis são duas publicações diferentes. Com o perfil
     * cadastrado, a chave é o ID dele (estável); sem perfil (marca só com o Zernio do tenant), cai
     * no nome, como sempre foi.
     */
    /**
     * Pares (perfil + rede) a partir das chaves `id:N|rede` de um envio com destinos exatos.
     * Chave antiga por nome de perfil não tem id e fica de fora.
     *
     * @param  array<int,string>  $chaves
     * @return list<array{profile_id:int,platform:string}>
     */
    public static function paresDasChaves(array $chaves): array
    {
        $pares = [];
        foreach ($chaves as $chave) {
            if (preg_match('/^id:(\d+)\|(.+)$/', (string) $chave, $m)) {
                $pares[] = ['profile_id' => (int) $m[1], 'platform' => $m[2]];
            }
        }

        return $pares;
    }

    public static function chaveFeito(?int $perfilId, string $perfilNome, string $rede): string
    {
        return ($perfilId !== null ? 'id:'.$perfilId : $perfilNome).'|'.$rede;
    }

    /**
     * O payload com o registro de entregas (`done`) relido da linha AGORA, com trava. Chamar dentro
     * da transação que grava o payload.
     *
     * POR QUE: o payload é montado de uma leitura anterior. Se um disparo agendado publicou nesse
     * intervalo, gravar o `done` antigo apagava a entrega nova, e a próxima tentativa repetia o post
     * naquela rede.
     *
     * @param  array<string,mixed>  $payload
     * @return array<string,mixed>
     */
    public static function comFeitosAtuais(int $draftId, array $payload): array
    {
        $atual = Draft::withoutGlobalScopes()->lockForUpdate()->find($draftId);
        if ($atual) {
            $payload['done'] = self::feitos($atual);
        }

        return $payload;
    }

    /**
     * A entrada de "já publicado" deste destino, ou null. Procura pela chave nova (id) e, se não
     * houver, pela antiga (nome do perfil) — registro de antes da mudança segue reconhecido.
     *
     * @param  array<string,array<string,mixed>>  $feitos
     * @return array<string,mixed>|null
     */
    public static function acharFeito(array $feitos, ?int $perfilId, string $perfilNome, string $rede): ?array
    {
        return $feitos[self::chaveFeito($perfilId, $perfilNome, $rede)]
            ?? ($perfilId !== null ? ($feitos[self::chaveFeito(null, $perfilNome, $rede)] ?? null) : null);
    }

    /**
     * Redes que já receberam esta peça (em qualquer perfil) — o que a tela mostra como "já publicado".
     *
     * @return array<int,string>
     */
    public static function redesFeitas(Draft $d): array
    {
        $redes = [];
        foreach (array_keys(self::feitos($d)) as $chave) {
            $redes[] = (string) substr((string) $chave, (int) strrpos((string) $chave, '|') + 1);
        }

        return array_values(array_unique($redes));
    }

    /**
     * Entregas por DESTINO (perfil + rede): é o que a tela precisa pra saber o que falta enviar.
     * "Instagram já publicado" não diz em qual perfil — publicar no perfil A não pode bloquear o
     * primeiro envio ao perfil B (e a autorização de repetir não pode alcançar o A por tabela).
     *
     * Registro antigo (só o nome do perfil) é traduzido pro id do perfil que HOJE tem esse nome;
     * se o perfil foi renomeado ou apagado antes desta mudança, o vínculo se perdeu e a entrada
     * sai com `profile_id` nulo.
     *
     * @return array<int,array{profile_id:int|null,profile:string|null,platform:string}>
     */
    public static function entregas(Draft $d): array
    {
        $porNome = null;
        $out = [];
        foreach (self::feitos($d) as $chave => $f) {
            $chave = (string) $chave;
            $pos = (int) strrpos($chave, '|');
            $rede = (string) ($f['platform'] ?? substr($chave, $pos + 1));
            $quem = substr($chave, 0, $pos);
            if (isset($f['profile_id']) && $f['profile_id'] !== null) {
                $out[] = ['profile_id' => (int) $f['profile_id'], 'profile' => $f['profile'] ?? null, 'platform' => $rede];
            } elseif (str_starts_with($quem, 'id:')) {
                $out[] = ['profile_id' => (int) substr($quem, 3), 'profile' => $f['profile'] ?? null, 'platform' => $rede];
            } else {
                $porNome ??= ($d->tenant?->profiles()->get(['id', 'name']) ?? collect())->groupBy('name');
                $ids = $porNome->get($quem)?->pluck('id')->all() ?? [];
                foreach ($ids === [] ? [null] : $ids as $id) {
                    $out[] = ['profile_id' => $id !== null ? (int) $id : null, 'profile' => $quem, 'platform' => $rede];
                }
            }
        }

        return $out;
    }

    /**
     * Grava a rede publicada NA HORA, uma a uma — e não só no fim do job.
     *
     * Se o worker morrer no meio do lote (timeout, deploy, OOM), o que já foi ao ar continua
     * registrado; sem isto a retomada republicaria as redes anteriores ao ponto da queda.
     * Lê-modifica-grava sob lock porque `publish` é um JSON só. Best-effort: o post já está no
     * ar, e falhar em anotar não pode derrubar as redes que ainda faltam.
     *
     * @param  array<string,mixed>  $res
     */
    public static function marcaFeito(Draft $d, string $chave, array $res, ?int $perfilId = null, string $perfil = '', string $rede = ''): void
    {
        if (! $d->exists) {
            return;
        }
        try {
            DB::transaction(function () use ($d, $chave, $res, $perfilId, $perfil, $rede) {
                $locked = Draft::withoutGlobalScopes()->lockForUpdate()->find($d->id);
                if (! $locked) {
                    return;
                }
                $publish = is_array($locked->publish) ? $locked->publish : [];
                $feitos = is_array($publish['done'] ?? null) ? $publish['done'] : [];
                $feitos[$chave] = [
                    'id' => isset($res['id']) ? (string) $res['id'] : null,
                    'url' => $res['url'] ?? null,
                    'at' => now()->toIso8601String(),
                    'profile_id' => $perfilId,
                    'profile' => $perfil,
                    'platform' => $rede,
                ];
                $publish['done'] = $feitos;
                $locked->update(['publish' => $publish]);
            });
        } catch (\Throwable $e) {
            Log::warning('PublishService: não registrou a rede publicada', ['draft' => $d->id, 'chave' => $chave, 'erro' => $e->getMessage()]);
        }
    }

    /**
     * Publica um rascunho nos PERFIS selecionados (publish.profile_ids) — 1..N profiles do Zernio.
     * Fan-out: cada perfil posta nas suas contas; o resultado de cada rede vem anotado com o perfil
     * (`profile`, `profile_id`) p/ a UI distinguir.
     *
     * DESTINO EXPLÍCITO NUNCA CAI NO PADRÃO (2026-12-13): o perfil padrão só entra quando o cliente
     * OMITIU o destino (`profile_ids` vazio). Se ele escolheu o perfil B e o B foi excluído antes do
     * disparo, o envio para B FALHA dizendo qual perfil sumiu — antes o worker não achava perfil
     * nenhum e publicava no padrão A, ou seja, num perfil que ninguém escolheu.
     *
     * `comment_id`/`comment_error` aparecem só no Reddit em formato imagem (ver redditPrimeiroComentario).
     *
     * `skipped` marca a rede que já tinha recebido a peça e não foi enviada de novo (ver feitos).
     *
     * @return array<int,array{platform:string,ok:bool,profile?:string,profile_id?:int|null,id?:string|null,url?:string|null,detail?:string,account_id?:string,skipped?:bool,comment_id?:string|null,comment_error?:string}>
     */
    public function publishDraft(Draft $d): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter(
            is_array($d->publish['profile_ids'] ?? null) ? $d->publish['profile_ids'] : [], 'is_numeric'
        ))));

        $results = [];
        if ($ids === []) {
            // Destino omitido: perfil padrão (ou o zernio_profile_id do tenant direto).
            $default = $d->tenant?->profiles()->where('is_default', true)->first();
            $results = $this->publishToProfile(
                $d,
                $default ? $default->zernio_profile_id : $d->tenant?->zernio_profile_id,
                (string) ($default?->name ?? $d->tenant?->name ?? 'perfil'),
                $default?->id !== null ? (int) $default->id : null,
            );
        } else {
            $existentes = $d->tenant?->profiles()->whereIn('id', $ids)->get()->keyBy('id') ?? collect();
            foreach ($ids as $id) {
                $profile = $existentes->get($id);
                $results = array_merge($results, $profile
                    ? $this->publishToProfile($d, $profile->zernio_profile_id, (string) $profile->name, (int) $profile->id)
                    : $this->perfilRemovido($d, $id));
            }
        }

        return self::semFalsaFalhaDeConexao($results);
    }

    /**
     * Resultado de um destino cujo perfil não existe mais: uma falha por rede que seria enviada,
     * com o nome que o perfil tinha quando o envio foi escolhido (publish.profile_names).
     *
     * @return array<int,array<string,mixed>>
     */
    private function perfilRemovido(Draft $d, int $perfilId): array
    {
        $nomes = is_array($d->publish['profile_names'] ?? null) ? $d->publish['profile_names'] : [];
        $nome = (string) ($nomes[(string) $perfilId] ?? $nomes[$perfilId] ?? '');
        $rotulo = $nome !== '' ? "«{$nome}» (id {$perfilId})" : "id {$perfilId}";
        Log::warning('PublishService: perfil escolhido não existe mais — nada foi publicado nele', ['draft' => $d->id, 'perfil' => $perfilId]);

        $out = [];
        foreach ($this->redesDoEnvio($d) as $rede) {
            $out[] = [
                'platform' => $rede, 'ok' => false, 'profile' => $nome !== '' ? $nome : "id {$perfilId}", 'profile_id' => $perfilId,
                'perfil_removido' => true,
                'detail' => "o perfil {$rotulo} não existe mais — não foi publicado nele nem em outro no lugar",
            ];
        }

        return $out;
    }

    /**
     * Redes que este envio tentaria em cada perfil: com texto, dentro da seleção (publish.platforms)
     * e fora o blog (descontinuado).
     *
     * @return array<int,string>
     */
    private function redesDoEnvio(Draft $d): array
    {
        $selected = is_array($d->publish['platforms'] ?? null) ? $d->publish['platforms'] : null;
        $redes = [];
        foreach (($d->texts ?? []) as $platform => $content) {
            if (trim((string) $content) === '' || $platform === 'blog') {
                continue;
            }
            if ($selected !== null && ! in_array($platform, $selected, true)) {
                continue;
            }
            $redes[] = (string) $platform;
        }

        return $redes;
    }

    /**
     * 🔌 Com vários perfis, cada rede vai para o perfil ONDE ELA ESTÁ CONECTADA.
     *
     * O fan-out tenta toda rede em todo perfil. Com Instagram num perfil e LinkedIn em outro, o
     * resultado trazia duas entregas e duas "falhas" ("conta não conectada") que não eram falha
     * nenhuma: a peça foi ao ar nas duas redes, e a tela dizia "Publicado em parte" (caso real do
     * o dono, 2026-12-07). Rede sem conta num perfil só é falha quando NENHUM perfil escolhido a
     * tem — aí sobra um aviso só, não um por perfil.
     *
     * @param  array<int,array<string,mixed>>  $results
     * @return array<int,array<string,mixed>>
     */
    public static function semFalsaFalhaDeConexao(array $results): array
    {
        $atendidas = [];
        foreach ($results as $r) {
            if (empty($r['unconnected'])) {
                $atendidas[(string) ($r['platform'] ?? '')] = true;
            }
        }

        $out = [];
        $avisadas = [];
        foreach ($results as $r) {
            $rede = (string) ($r['platform'] ?? '');
            $semConta = ! empty($r['unconnected']);
            unset($r['unconnected']);
            if ($semConta) {
                if (isset($atendidas[$rede]) || isset($avisadas[$rede])) {
                    continue; // outro perfil escolhido tem a rede, ou ela já foi avisada uma vez
                }
                $avisadas[$rede] = true;
            }
            $out[] = $r;
        }

        return $out;
    }

    /**
     * Publica cada rede COM texto do rascunho nas contas de UM perfil (zernioProfileId).
     * Vídeo manda 1 (o Short final, sem `scene`); senão até 4 imagens. Cada resultado é anotado
     * com `profile` (nome do perfil).
     *
     * @return array<int,array{platform:string,ok:bool,profile:string,id?:string|null,url?:string|null,detail?:string,account_id?:string,skipped?:bool}>
     */
    private function publishToProfile(Draft $d, ?string $zernioProfileId, string $profileName, ?int $profileId = null): array
    {
        $accounts = $this->zernio->listAccounts($zernioProfileId);
        $accMap = [];
        foreach ($accounts as $acc) {
            $accMap[$acc['platform'] ?? ''] = $acc['_id'] ?? null;
        }

        // #5: seleção de redes do submit (publish.platforms). null = publica todas com texto (retrocompat).
        $selected = is_array($d->publish['platforms'] ?? null) ? $d->publish['platforms'] : null;
        // Comunidade do Reddit (subreddit) escolhida no submit. Vazio = subreddit padrão da conta.
        $subreddit = trim((string) ($d->publish['reddit_subreddit'] ?? ''));
        // Formato escolhido no submit (texto | imagem). Rascunho antigo, sem o campo, cai em
        // 'texto' — o default do serviço.
        $redditFormato = self::redditFormato($d->publish['reddit_formato'] ?? null);
        $redditTitulo = trim((string) ($d->publish['reddit_title'] ?? ''));
        // ♻️ Redes que já receberam esta peça (ver feitos) e o consentimento pra repetir.
        $feitos = self::feitos($d);
        // Consentimento pra repetir: `republish_destinos` (lista de destinos, o que a tela manda)
        // vale SÓ pra eles; sem a lista, o `republish` booleano antigo vale pra todos (integrações).
        $autorizados = is_array($d->publish['republish_destinos'] ?? null) ? $d->publish['republish_destinos'] : null;
        $republicarTudo = $autorizados === null && (bool) ($d->publish['republish'] ?? false);

        // 🎯 Destinos exatos (perfil + rede) de um reenvio de recuperação (revisão 7, A1): quando a
        // lista existe, só estes pares são tentados. Sem ela (envio normal), vale perfis × redes.
        $destinos = is_array($d->publish['destinos'] ?? null) ? array_map('strval', $d->publish['destinos']) : null;

        $results = [];
        // Revisão 6 (achado 03): com seleção, percorre as redes ESCOLHIDAS, não os textos. Rede
        // escolhida que perdeu o texto depois do agendamento cai na validação abaixo e sai como
        // falha dela (a peça fica "publicada em parte"), em vez de sumir do resultado.
        $redes = $selected ?? array_keys($d->texts ?? []);
        foreach (array_unique(array_map('strval', $redes)) as $platform) {
            if ($destinos !== null && $profileId !== null && ! in_array(self::chaveFeito($profileId, '', (string) $platform), $destinos, true)) {
                continue; // reenvio de recuperação: este perfil+rede não é um dos destinos escolhidos
            }
            $content = (string) (($d->texts ?? [])[$platform] ?? '');
            if ($selected === null && trim($content) === '') {
                continue; // sem seleção (retrocompat): publica só as redes com texto
            }
            // Mídia DESTA plataforma: itens marcados p/ ela OU sem marcação (platforms vazio = serve todas, retrocompat).
            // SÓ o vídeo FINAL é publicado: os clipes por cena da história têm o campo `scene`
            // (são intermediários) e ficam de fora — publica o Short montado (sem `scene`).
            ['videos' => $videos, 'imagens' => $images] = ValidaPublicacao::midia($d, (string) $platform);
            // 🤖 Selo de IA: escolha do cliente no envio (publish.ai_label) ou, sem escolha, pela
            // origem da mídia que vai para esta rede (ver midiaDeIa).
            $fontesDaRede = $videos !== [] ? [end($videos)] : array_slice($images, -4);
            $selarIa = $fontesDaRede !== [] && (isset($d->publish['ai_label'])
                ? (bool) $d->publish['ai_label']
                : self::midiaDeIa($fontesDaRede));
            if ($videos !== []) {
                $last = end($videos);
                $media = [['type' => 'video', 'url' => $last['url']]];
            } else {
                // Imagens: webp → JPEG (Instagram/TikTok só aceitam JPG/PNG; detecção por magic bytes).
                $media = self::normalizeMediaForPublish(array_map(fn ($m) => ['type' => 'image', 'url' => $m['url']], array_slice($images, -4)));
            }
            // Regras POR REDE (Instagram: GIF → JPEG 1º frame) — depois do normalize, antes do snapshot.
            $media = self::mediaForPlatform($platform, $media);
            // Snapshot do que foi publicado NESTA rede (texto + mídia) — guardado no arquivo
            // pra o detalhe mostrar o conteúdo por rede (cada rede tem o seu texto). Normaliza
            // a mídia pra {kind,url} (igual ao resto do app).
            $netMedia = array_map(fn ($m) => ['kind' => $m['type'] ?? 'image', 'url' => $m['url']], $media);
            $snap = ['text' => (string) $content, 'media' => $netMedia, 'profile' => $profileName, 'profile_id' => $profileId];
            if ($platform === 'blog') {
                continue; // blog descontinuado como rede — ignora rascunhos legados sem publicar/poluir o resultado
            }
            // ♻️ JÁ PUBLICADO neste perfil+rede e ninguém pediu pra repetir: não envia de novo.
            // Sai como ok (a peça ESTÁ no ar nessa rede) e marcado `skipped`, pra tela dizer
            // "já publicado" em vez de fingir um envio novo.
            $chave = self::chaveFeito($profileId, $profileName, (string) $platform);
            $feito = self::acharFeito($feitos, $profileId, $profileName, (string) $platform);
            $republicar = $republicarTudo || ($autorizados !== null && in_array($chave, $autorizados, true));
            if (! $republicar && $feito !== null) {
                $results[] = array_merge([
                    'platform' => $platform, 'ok' => true, 'skipped' => true,
                    'id' => $feito['id'] ?? null,
                    'url' => $feito['url'] ?? null,
                    'detail' => 'já publicado — não repetido',
                ], $snap);

                continue;
            }
            // ✅ Validação antes de publicar: o que a rede recusaria não sai daqui. Falha só desta
            // rede, com o motivo; as outras seguem.
            if (($motivo = ValidaPublicacao::daRede($d, (string) $platform)) !== null) {
                $results[] = array_merge(['platform' => $platform, 'ok' => false, 'detail' => 'não publicado: '.$motivo, 'invalido' => true], $snap);

                continue;
            }
            $accountId = $accMap[$platform] ?? null;
            if (! $accountId) {
                // `unconnected` é marca interna: publishDraft decide se isto é falha de verdade
                // (nenhum perfil tem a rede) ou só "não é neste perfil" (ver semFalsaFalhaDeConexao).
                $results[] = array_merge(['platform' => $platform, 'ok' => false, 'detail' => 'conta não conectada', 'unconnected' => true], $snap);

                continue;
            }
            // 🎯 Título do YouTube: o escolhido no envio; vazio = o escolhido no pacote de
            // publicação (ver PacotePublicacao); vazio também = a palavra-chave, como sempre foi.
            $title = $platform === 'youtube'
                ? TituloScore::paraYoutube(
                    trim((string) ($d->publish['youtube_title'] ?? '')) ?: (string) ($d->pacote['titulo_escolhido'] ?? ''),
                    (string) $d->keyword,
                )
                : null;
            // 👽 REDDIT: alvo (comunidade r/ ou perfil u/), título e formato do post. Ver
            // redditPlatformData — é lá que mora o porquê de `forceSelf`. O snapshot guarda o
            // alvo COMO O CLIENTE ESCREVEU, pro repost reusar a mesma escolha.
            $platformData = [];
            if ($platform === 'reddit') {
                $platformData = self::redditPlatformData($subreddit, (string) $content, $media !== [], $redditFormato, $redditTitulo);
                $snap['subreddit'] = $subreddit;
                $snap['reddit_formato'] = $redditFormato; // o repost repete a MESMA escolha
                $snap['reddit_title'] = $platformData['title'];
                // 🎞️ IMAGEM → VIDEOGIF NATIVO: no formato imagem, a arte sobe como clipe em loop
                // silencioso e passa a viver no v.redd.it (ver redditVideogif pro porquê). Só
                // quando a peça é UMA imagem — vídeo já é nativo, e galeria perderia as outras.
                if ($redditFormato === self::REDDIT_IMAGEM && $videos === [] && count($media) === 1
                    && ($gif = $this->redditVideogif((string) $media[0]['url']))) {
                    $media = [['type' => 'video', 'url' => $gif]];
                    $platformData['videogif'] = true;
                    $snap['media'] = [['kind' => 'image', 'url' => $netMedia[0]['url'] ?? $gif]]; // arquivo mostra a ARTE, não o invólucro
                }
            }
            if ($selarIa && $media !== []) {
                $aviso = self::avisoIa((string) $platform, ($media[0]['type'] ?? '') === 'video' && empty($platformData['videogif']));
                $platformData += $aviso;
                $snap['ai_label'] = $aviso !== [];
            }
            // TikTok FOTO-POST: a rede usa o texto como TÍTULO do slideshow (teto 90 chars) — o
            // texto cheio da rede estouraria (erro 400). Publica a 1ª linha/corte seguro ≤90.
            $postContent = match (true) {
                $platform === 'tiktok' && $videos === [] => self::tiktokPhotoTitle((string) $content),
                // Post self forçado: a mídia não sobe como nativa, então vai no corpo em Markdown.
                $platform === 'reddit' => self::redditContent((string) $content, $media, (bool) ($platformData['forceSelf'] ?? false)),
                default => (string) $content,
            };
            $res = $this->zernio->createPost($platform, $accountId, $postContent, $title, $media, true, $platformData);
            // 👽 REDDIT, formato IMAGEM: o corpo não cabe no post (post de imagem só tem título),
            // então vai no PRIMEIRO COMENTÁRIO — que é o costume da própria rede e como a peça
            // fica completa: foto no feed + texto logo abaixo.
            if ($platform === 'reddit' && ($res['ok'] ?? false) && ! empty($res['id'])) {
                $res = array_merge($res, $this->redditPrimeiroComentario(
                    (string) $res['id'], $accountId, (string) $content, $platformData, $media
                ));
            }
            if ($res['ok'] ?? false) {
                self::marcaFeito($d, $chave, $res, $profileId, $profileName, (string) $platform); // na hora, não no fim do lote
                $meta = $d->texts_meta[$platform] ?? [];
                SinalDeUso::registrar((int) $d->tenant_id, (int) $d->id, 'publicado', [
                    'rede' => $platform,
                    'midia' => $media[0]['type'] ?? 'nenhuma',
                    'selo_ia' => (bool) ($snap['ai_label'] ?? false),
                    'texto_editado' => isset($meta['gerado']) ? $meta['gerado'] !== md5(trim((string) $content)) : null,
                    'aviso_fatos' => SinalDeUso::temAvisoDeFatos((array) ($meta['flags'] ?? [])),
                ]);
            }
            // A conta externa em que foi ao ar fica no registro: o Histórico pede confirmação se, na
            // hora de republicar, o perfil estiver ligado a outra conta (revisão 8, B2).
            $results[] = array_merge(['platform' => $platform, 'account_id' => (string) $accountId], $res, $snap);
        }

        return $results;
    }

    /**
     * Publica o CORPO da peça como primeiro comentário do post no Reddit.
     *
     * Só faz sentido no formato IMAGEM: no self post (`forceSelf`) o corpo já foi publicado no
     * próprio post, e repetir viraria eco. Sem corpo (texto de uma linha), não há o que comentar.
     *
     * BEST-EFFORT: o post já está no ar quando isto roda. Se o comentário falhar, a publicação
     * continua válida — anota `comment_error` no resultado pra aparecer no arquivo, e não estorna
     * nada. O que NÃO pode acontecer é o inverso: derrubar uma peça publicada por causa do comentário.
     *
     * @param  array<string,mixed>  $platformData
     * @param  array<int,mixed>  $media
     * @return array{comment_id?:string|null,comment_error?:string}
     */
    private function redditPrimeiroComentario(string $postId, string $accountId, string $content, array $platformData, array $media): array
    {
        if (($platformData['forceSelf'] ?? false) || $media === []) {
            return [];
        }
        $corpo = self::redditBody($content);
        if ($corpo === '') {
            return [];
        }
        $c = $this->zernio->commentOnPost($postId, $accountId, $corpo);

        return $c['ok'] ? ['comment_id' => $c['commentId'] ?? null] : ['comment_error' => $c['detail'] ?? 'falhou'];
    }
}
