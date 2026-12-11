<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * CATÁLOGO ÚNICO DE ESTILOS do Estúdio (imagem e vídeo) — docs/PROPOSTA-CATALOGO-ESTILOS.md.
 *
 * Fonte única, em código (app/Support/estilos-catalogo.php), igual para TODAS as marcas. Não é
 * tabela: `prompts` tem tenant_id NOT NULL com RLS FORCE, e semear 70+ linhas por marca criaria
 * cópias que divergem. Aqui não há DDL, nem migração, nem policy: o app só LÊ.
 *
 * Um estilo = técnica base (o slug que o engine já entende) + direção (texto em inglês que entra
 * no prompt exatamente como uma persona). O cliente manda só o `estiloId`; o texto da direção e a
 * técnica são resolvidos AQUI, nunca aceitos do request. As personas do próprio cliente (tabela
 * `prompts`) seguem funcionando ao lado, pelo `personaId`.
 */
final class EstiloCatalogo
{
    /** Grupo dos formatos de vídeo (Gancho viral, Produto 360°…): só existem no vídeo. */
    public const FAMILIA_FORMATO = 'Formato';

    /** Ordem das famílias no seletor. */
    public const ORDEM_FAMILIAS = [
        'Foto e cinema', 'Produto e comida', '3D', 'Ilustração', 'Pintura', 'Gráfico', 'Retrô e futuro', self::FAMILIA_FORMATO,
    ];

    /** Teto da direção composta (estilo + cor): o personaDirective do engine corta em 1200 runas. */
    private const TETO = 1200;

    /** @var list<array<string,mixed>>|null */
    private static ?array $itens = null;

    /** @return list<array<string,mixed>> */
    public static function todos(): array
    {
        return self::$itens ??= require __DIR__.'/estilos-catalogo.php';
    }

    /** Entrada pelo id, ou null (id desconhecido nunca vira erro: cai no comportamento sem estilo). */
    public static function achar(mixed $id): ?array
    {
        if (! is_string($id) || $id === '') {
            return null;
        }
        foreach (self::todos() as $e) {
            if ($e['id'] === $id) {
                return $e;
            }
        }

        return null;
    }

    /** Direção (texto em inglês) do estilo para o alvo; null se o estilo não existe nesse alvo. */
    public static function direcao(string $id, string $kind): ?string
    {
        $e = self::achar($id);
        $t = $e[$kind === 'video' ? 'video' : 'imagem'] ?? null;

        return is_string($t) && $t !== '' ? $t : null;
    }

    /**
     * Lista para o seletor (GET /api/estilos), já filtrada pelo alvo e agrupada por família.
     * Não manda o texto da direção: o cliente só escolhe, quem resolve é o servidor.
     *
     * @return list<array{familia:string,itens:list<array{id:string,titulo:string,tecnica:string}>}>
     */
    public static function agrupado(string $kind): array
    {
        $porFamilia = [];
        foreach (self::todos() as $e) {
            if (self::direcao($e['id'], $kind) === null) {
                continue;
            }
            // Formato é peça de vídeo: a direção de imagem dele serve aos quadros das cenas
            // (CenaController), não ao seletor de estilo da imagem avulsa.
            if ($kind !== 'video' && $e['familia'] === self::FAMILIA_FORMATO) {
                continue;
            }
            $porFamilia[$e['familia']][] = [
                'id' => $e['id'],
                'titulo' => $e['titulo'],
                // o que o seletor grava no `style` (o servidor reconfirma): técnica de imagem ou slug de vídeo
                'tecnica' => $kind === 'video' ? (string) $e['video_style'] : (string) $e['tecnica'],
            ];
        }
        $out = [];
        foreach (self::ORDEM_FAMILIAS as $f) {
            if (isset($porFamilia[$f])) {
                $out[] = ['familia' => $f, 'itens' => $porFamilia[$f]];
                unset($porFamilia[$f]);
            }
        }
        foreach ($porFamilia as $f => $itens) { // família fora da ordem (futuro): vai no fim
            $out[] = ['familia' => $f, 'itens' => $itens];
        }

        return $out;
    }

    /**
     * Direção do estilo escolhido NO REQUEST (`estiloId`), para o alvo. null = nenhum estilo do
     * catálogo foi pedido (ou o id não existe nesse alvo) → o chamador segue o caminho de antes.
     */
    public static function direcaoDoRequest(Request $r, string $kind): ?string
    {
        $id = $r->input('estiloId');

        return is_string($id) ? self::direcao($id, $kind) : null;
    }

    /**
     * Junta a direção do estilo (ou persona do cliente) com a persona de COR do cliente. O engine
     * corta a persona em 1200 runas, então a cor só entra se couber depois da direção — sem isso
     * seria cortada em silêncio e o cliente veria o seletor de Cor sem efeito.
     */
    public static function compor(string $base, string $cor): string
    {
        $cor = trim($cor);
        if ($cor === '') {
            return $base;
        }
        if (trim($base) === '') {
            return $cor;
        }
        $sobra = self::TETO - mb_strlen($base) - 1;

        return $sobra > 80 ? $base."\n".mb_substr($cor, 0, $sobra) : $base;
    }

    /**
     * Técnica do request quando o front NÃO mandou uma. Desde 2026-12-07 a Técnica voltou a ser um
     * seletor próprio (pedido do dono): a escolha dele vale e o estilo só acrescenta a direção.
     * Sem `style` no pedido (chamadas antigas, MCP), usa a técnica base do estilo como antes.
     */
    public static function aplicarTecnica(Request $r, string $kind): void
    {
        if ($r->filled('style')) {
            return;
        }
        $e = self::achar($r->input('estiloId'));
        if (! $e || self::direcao($e['id'], $kind) === null) {
            return;
        }
        $slug = $kind === 'video' ? (string) $e['video_style'] : (string) $e['tecnica'];
        if ($slug !== '') {
            $r->merge(['style' => $slug]);
        } elseif ($kind === 'video') {
            $r->merge(['style' => 'realista']); // sem diretiva própria no engine → nenhuma imposição
        }
    }
}
