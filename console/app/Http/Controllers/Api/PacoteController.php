<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Draft;
use App\Models\Profile;
use App\Models\Tenant;
use App\Support\AntiEstatico;
use App\Support\Audit;
use App\Support\CanalDoPerfil;
use App\Support\MarcaAtiva;
use App\Support\PacotePublicacao;
use App\Support\Pauta;
use App\Support\PlanoDeCenas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 📦 Pacote de publicação, checagem anti-estático, arquivo do canal e pauta sem repetição.
 *
 * Nada aqui chama IA nem gasta crédito: tudo sai do que o rascunho e a marca já têm
 * (ver docs/PACOTE-DE-PUBLICACAO.md). Por isso as rotas só levam o throttle nomeado.
 */
class PacoteController extends Controller
{
    private function tenant(Request $r): Tenant
    {
        $t = MarcaAtiva::obrigatoria($r);

        return $t;
    }

    private function draft(Request $r, Tenant $t): Draft
    {
        return Draft::where('id', $r->input('draftId'))->where('tenant_id', $t->id)->firstOrFail();
    }

    /**
     * GET /api/studio/pacote?draftId=&profileId=&regerar=0|1&musica=0|1
     * → pacote salvo (ou montado agora), avisos anti-estático e o resumo do plano de cenas.
     */
    public function show(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $t);
        $canal = CanalDoPerfil::de(CanalDoPerfil::perfil($t->id, $r->input('profileId')));

        $montado = PacotePublicacao::montar($d, $canal);
        $salvo = is_array($d->pacote) && ! $r->boolean('regerar') ? $d->pacote : null;
        // Os campos editáveis vêm do salvo; capítulos e créditos são sempre os de agora (dependem
        // do vídeo montado, que pode ter mudado depois da edição).
        $pacote = $salvo ? array_merge($montado, PacotePublicacao::limpar($salvo)) : $montado;

        return response()->json([
            'ok' => true,
            'pacote' => $pacote,
            'editado' => $salvo !== null,
            'link_padrao' => $canal['link_padrao'],
        ] + $this->checagem($r, $d, $canal));
    }

    /**
     * PATCH /api/studio/pacote { draftId, titulos[], titulo_escolhido, descricao, tags[], hashtags[], aplicar_youtube? }
     * → grava a edição. `aplicar_youtube` copia a descrição para o texto do YouTube do rascunho
     * (só se o YouTube já é rede do post: não cria rede nova por aqui).
     */
    public function update(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $t);
        $pacote = PacotePublicacao::limpar((array) $r->all());
        // Relê o rascunho com trava: um job de texto que termina agora grava outra rede no mesmo
        // `texts`, e regravar a cópia lida antes apagaria esse texto (varredura de 2026-12-13).
        $res = DB::transaction(function () use ($r, $d, $pacote) {
            $atual = Draft::whereKey($d->id)->lockForUpdate()->firstOrFail();
            $upd = ['pacote' => $pacote];
            if (! $r->boolean('aplicar_youtube')) {
                $atual->update($upd);

                return false;
            }
            $texts = is_array($atual->texts) ? $atual->texts : [];
            if (! array_key_exists('youtube', $texts)) {
                return null;
            }
            $desc = trim($pacote['descricao']);
            if ($pacote['hashtags'] !== []) {
                $desc .= ($desc !== '' ? "\n\n" : '').implode(' ', $pacote['hashtags']);
            }
            $texts['youtube'] = $desc;
            $atual->update($upd + ['texts' => $texts]);

            return true;
        });
        if ($res === null) {
            return response()->json(['ok' => false, 'error' => 'O YouTube não é rede deste post. Gere o texto do YouTube antes de aplicar o pacote.'], 422);
        }
        $aplicado = $res;
        Audit::log('studio.pacote.salvo', ['tenant_id' => $t->id, 'draft_id' => $d->id, 'aplicado_youtube' => $aplicado]);

        return response()->json(['ok' => true, 'pacote' => $pacote, 'aplicado_youtube' => $aplicado]);
    }

    /** GET /api/studio/anti-estatico?draftId=&profileId=&musica=0|1 → só os avisos. */
    public function antiEstatico(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $d = $this->draft($r, $t);
        $canal = CanalDoPerfil::de(CanalDoPerfil::perfil($t->id, $r->input('profileId')));

        return response()->json(['ok' => true] + $this->checagem($r, $d, $canal));
    }

    /**
     * @param  array<string,mixed>  $canal
     * @return array{avisos:array<int,array<string,mixed>>,plano:array<string,mixed>}
     */
    private function checagem(Request $r, Draft $d, array $canal): array
    {
        $plano = PlanoDeCenas::doRascunho($d);
        // Música: o /shortform (vídeo narrado) põe trilha por padrão; o /concat-clips (Movies) não.
        $musica = $r->has('musica') ? $r->boolean('musica') : $plano['origem'] === 'story';

        return [
            'avisos' => AntiEstatico::checar($plano['cenas'], $canal, $musica),
            'plano' => [
                'origem' => $plano['origem'],
                'cenas' => count($plano['cenas']),
                'duracao' => round(array_sum(array_column($plano['cenas'], 'duracao')), 1),
                'medida' => $plano['cenas'] !== [] && ! in_array(false, array_column($plano['cenas'], 'medida'), true),
                'formato' => $plano['formato'],
                'musica' => $musica,
            ],
        ];
    }

    /** GET /api/profiles/{profile}/canal → arquivo do canal + backlog anotado (o que já foi feito). */
    public function canal(Request $r, int $profile): JsonResponse
    {
        $t = $this->tenant($r);
        $p = Profile::where('tenant_id', $t->id)->findOrFail($profile);
        $canal = CanalDoPerfil::de($p);

        return response()->json(['ok' => true, 'canal' => $canal, 'pauta' => Pauta::anotar($canal['backlog'], Pauta::produzidos($t->id))]);
    }

    /** PUT /api/profiles/{profile}/canal { link_padrao, horarios[], tempo_max_fonte, backlog[], ... } */
    public function canalUpdate(Request $r, int $profile): JsonResponse
    {
        $t = $this->tenant($r);
        $p = Profile::where('tenant_id', $t->id)->findOrFail($profile);

        $link = trim((string) $r->input('link_padrao', ''));
        $canal = CanalDoPerfil::normalizar(array_merge(CanalDoPerfil::de($p), (array) $r->all()));
        if ($link !== '' && $canal['link_padrao'] === '') {
            return response()->json(['ok' => false, 'error' => 'O link padrão precisa começar com http:// ou https://.'], 422);
        }
        if ($r->has('horarios') && CanalDoPerfil::horarios($r->input('horarios')) === []) {
            return response()->json(['ok' => false, 'error' => 'Informe ao menos um horário no formato 12:00.'], 422);
        }
        // Grava relendo com trava; as notas do que o piloto aprendeu nunca vêm da tela (rota própria).
        $pedido = array_diff_key((array) $r->all(), ['aprendizados' => true]);
        $canal = CanalDoPerfil::mudar($p, fn (array $atual) => array_merge($atual, $pedido));
        Audit::log('profile.canal.salvo', ['tenant_id' => $t->id, 'profile_id' => $p->id]);

        return response()->json(['ok' => true, 'canal' => $canal, 'pauta' => Pauta::anotar($canal['backlog'], Pauta::produzidos($t->id))]);
    }

    /**
     * GET /api/studio/pauta/checar?tema=&draftId= → o tema já foi produzido pela marca?
     * Não bloqueia: devolve o rascunho parecido para a tela avisar.
     */
    public function checarTema(Request $r): JsonResponse
    {
        $t = $this->tenant($r);
        $tema = mb_substr(trim((string) $r->input('tema', '')), 0, 300);
        if ($tema === '') {
            return response()->json(['ok' => false, 'error' => 'Informe o tema.'], 422);
        }
        $exceto = is_numeric($r->input('draftId')) ? (int) $r->input('draftId') : null;
        $ja = Pauta::jaProduzido($tema, Pauta::produzidos($t->id, $exceto));

        return response()->json(['ok' => true, 'repetido' => $ja !== null, 'parecido_com' => $ja]);
    }
}
