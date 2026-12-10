<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Uma entrada do DICIONÁRIO DE PRONÚNCIA: "palavra escrita → como falar". profile_id NULL = vale
 * para a marca inteira; preenchido = só para aquele perfil (e vence a da marca).
 *
 * @property int $tenant_id
 * @property int|null $profile_id
 * @property string $palavra
 * @property string $fala
 */
class Pronuncia extends Model
{
    use BelongsToTenant;

    protected $table = 'pronuncias';

    protected $fillable = ['tenant_id', 'profile_id', 'palavra', 'fala'];

    /**
     * O dicionário que vale para a narração: entradas da marca + as do perfil (o perfil vence).
     *
     * @return array<string,string> [palavra => fala]
     */
    public static function dicionario(int $tenantId, ?int $profileId = null): array
    {
        $linhas = self::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where(fn ($q) => $profileId ? $q->whereNull('profile_id')->orWhere('profile_id', $profileId) : $q->whereNull('profile_id'))
            ->orderByRaw('profile_id IS NULL DESC') // marca primeiro, perfil por cima
            ->get(['palavra', 'fala', 'profile_id']);
        $out = [];
        $chave = [];
        foreach ($linhas as $l) {
            $k = mb_strtolower($l->palavra);
            if (isset($chave[$k])) {
                unset($out[$chave[$k]]);
            }
            $chave[$k] = $l->palavra;
            $out[$l->palavra] = $l->fala;
        }

        return $out;
    }
}
