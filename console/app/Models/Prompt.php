<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class Prompt extends Model
{
    /**
     * Personas de direção de fotografia aplicadas no modo "Automático" do Estilo. Os títulos
     * levavam o nome da fonte ("BUDO") e o dono pediu para tirar (2026-12-07): o cliente vê o
     * título no seletor. A migração 2026_12_07_190000 renomeia; os títulos antigos ficam aceitos
     * aqui para a busca não falhar entre o deploy e a migração.
     */
    public const DIRETOR_FOTO_IMAGEM = ['🎬 Diretor de Fotografia', '🎬 Diretor de Fotografia (BUDO)'];

    public const DIRETOR_FOTO_VIDEO = ['🎬 Diretor de Fotografia (Vídeo)', '🎬 Diretor de Fotografia (BUDO — Vídeo)'];

    // AUD-020: global scope tenant_id (defesa em profundidade) + relação tenant().
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'title', 'kind', 'content'];

    /** Conteúdo de uma persona do PRÓPRIO tenant, do kind pedido ('' se não existe, é de outra marca ou de outro kind).
     *  O texto nunca vem do cliente: ele manda o id e o servidor resolve (usado pela persona de Cor). */
    public static function conteudoDoTenant(int $tenantId, mixed $id, string $kind): string
    {
        if (! is_scalar($id) || $id === '' || $id === 0 || $id === '0') {
            return '';
        }

        return (string) (static::where('tenant_id', $tenantId)->personas($kind)->find($id)?->content ?? '');
    }

    /** Personas de estilo visual (o select de persona do Studio). NULL = prompt de texto. */
    public function scopePersonas($query, ?string $kind = null)
    {
        $query->whereNotNull('kind');

        return $kind ? $query->where('kind', $kind) : $query;
    }
}
