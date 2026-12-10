<?php

namespace App\Support;

/**
 * 🧠 SKILLS do Vídeo — as REGRAS de cada etapa (roteiro → storyboard → montar → filme), em código.
 *
 * Catálogo global e SÓ DE LEITURA (igual ao EstiloCatalogo: sem tabela, sem migração). Cada skill é
 * uma regra de ofício escrita com palavras da casa: o cliente vê o NOME comercial e a etapa onde
 * ela vale — nunca a origem. Por isso este arquivo não guarda `origem`, e o endpoint (GET
 * /api/skills) devolve só {id, nome, etapa, tipo}. Teste: SkillsTest varre a resposta e os textos
 * por termos proibidos.
 *
 * `tipo`: etapa (muda o fluxo) · direcao (texto que entra na geração) · checagem (regra em código,
 * não entra no prompt, para não gastar o teto de caracteres da direção).
 */
final class Skills
{
    /** @var list<array{id:string,nome:string,etapa:string,tipo:string,aplica_em:string,regra:string}> */
    private const TODAS = [
        [
            'id' => 'gancho-forte', 'nome' => 'Gancho forte', 'etapa' => 'roteiro', 'tipo' => 'direcao', 'aplica_em' => 'texto',
            'regra' => 'O primeiro capítulo prende nos 2 primeiros segundos: abra com um fato concreto, um número ou uma imagem inesperada, que se entenda até sem som — nunca com saudação, apresentação ou "neste vídeo".',
        ],
        [
            'id' => 'fecho-que-conclui', 'nome' => 'Fecho que conclui', 'etapa' => 'roteiro', 'tipo' => 'direcao', 'aplica_em' => 'texto',
            'regra' => 'O último capítulo fecha a ideia e não termina num "mas". Se houver chamada para ação, é uma só, dita sem rodeio.',
        ],
        [
            'id' => 'fala-que-cabe', 'nome' => 'Fala que cabe na cena', 'etapa' => 'roteiro', 'tipo' => 'checagem', 'aplica_em' => 'texto',
            'regra' => 'A frase falada tem de caber no tempo da cena (cerca de 12 caracteres por segundo, menos um respiro). A voz nunca é acelerada para caber: quem encurta é o texto.',
        ],
        [
            'id' => 'ficha-antes-do-filme', 'nome' => 'Ficha antes do filme', 'etapa' => 'roteiro', 'tipo' => 'etapa', 'aplica_em' => 'imagem',
            'regra' => 'Todo personagem que se repete tem ficha (imagem-base e trava de identidade) antes do primeiro quadro. Descrição em palavras não segura o rosto; a referência anexada segura.',
        ],
        [
            'id' => 'quadro-aprovado-antes-de-animar', 'nome' => 'Quadro aprovado antes de animar', 'etapa' => 'storyboard', 'tipo' => 'etapa', 'aplica_em' => 'video',
            'regra' => 'Cada cena tem o seu quadro, e a animação só liga com ele aprovado: o quadro custa pouco e o clipe custa caro, então o erro se pega no lado barato.',
        ],
        [
            'id' => 'quadro-em-prosa-limpa', 'nome' => 'Quadro em prosa limpa', 'etapa' => 'storyboard', 'tipo' => 'direcao', 'aplica_em' => 'imagem',
            'regra' => 'Plain prose scene description. No text, letters, logos or watermarks inside the image; at most two dominant colors; every light has a visible source with natural shadow falloff; real surface texture, no plastic sheen; no empty pure-black background.',
        ],
        [
            'id' => 'camera-pelo-estilo', 'nome' => 'Câmera pelo estilo', 'etapa' => 'montar', 'tipo' => 'direcao', 'aplica_em' => 'video',
            'regra' => 'The style decides the camera: flat or illustrated styles keep the camera still and animate only the subject; 3D and live-action styles may move the camera, one clear move per shot.',
        ],
        [
            'id' => 'um-motor-por-filme', 'nome' => 'Um motor por filme', 'etapa' => 'montar', 'tipo' => 'checagem', 'aplica_em' => 'video',
            'regra' => 'O motor de vídeo e a duração da cena ficam gravados com o storyboard e valem para o filme todo: trocar de motor no meio denuncia a emenda na montagem.',
        ],
    ];

    /** Estilos "chapados" (2D/ilustrados): a câmera fica parada. Vox entra por doutrina própria. */
    private const TECNICAS_CHAPADAS = ['anime'];

    /** Lista pública: só o que o cliente pode ver. */
    public static function publicas(): array
    {
        return array_map(fn ($s) => ['id' => $s['id'], 'nome' => $s['nome'], 'etapa' => $s['etapa'], 'tipo' => $s['tipo']], self::TODAS);
    }

    public static function achar(string $id): ?array
    {
        foreach (self::TODAS as $s) {
            if ($s['id'] === $id) {
                return $s;
            }
        }

        return null;
    }

    /** Regras de ROTEIRO (PT-BR) que entram em `extra_rules` do /v1/beats, antes das do cliente. */
    public static function regrasDoRoteiro(): string
    {
        return 'REGRAS DE OFÍCIO: '.self::achar('gancho-forte')['regra'].' '.self::achar('fecho-que-conclui')['regra'];
    }

    /** Regra curta anexada ao prompt do QUADRO genérico (o Vox tem doutrina visual própria). */
    public static function regraDoQuadro(): string
    {
        return ' '.self::achar('quadro-em-prosa-limpa')['regra'];
    }

    /** Regra de câmera anexada ao prompt do CLIPE genérico, conforme a técnica. */
    public static function regraDeCamera(string $tecnica): string
    {
        return in_array($tecnica, self::TECNICAS_CHAPADAS, true)
            ? ' Camera stays locked and still; animate only the subject and the elements, never the camera.'
            : ' One clear camera move per shot, no whip pans.';
    }
}
