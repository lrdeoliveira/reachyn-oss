<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Personagem do elenco pronto — catálogo global, sem tenant (ver a migração elenco_pronto). */
class ElencoPronto extends Model
{
    protected $table = 'elenco_pronto';

    protected $fillable = ['chave', 'nome', 'papel', 'descricao', 'estilo', 'base_url', 'ordem', 'ativo'];

    protected $casts = ['ativo' => 'boolean'];

    /** Os que o cliente pode usar: ativos e já com imagem. */
    public static function disponiveis()
    {
        return static::query()->where('ativo', true)->whereNotNull('base_url')->orderBy('ordem')->get();
    }
}
