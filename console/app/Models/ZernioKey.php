<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Uma conta Zernio. Do operador (organization_id nulo, pool global) ou PRÓPRIA de um cliente
 * (organization_id preenchido, autorizada por OAuth). Chave/tokens cifrados em repouso.
 * Ver a migration 2026_12_01_120000_cria_zernio_keys para o porquê de existirem várias.
 *
 * @property Carbon|null $token_expires_at cast datetime (o Larastan lia a coluna como string)
 */
class ZernioKey extends Model
{
    protected $fillable = ['organization_id', 'label', 'api_key', 'refresh_token', 'token_expires_at', 'workspace_id', 'free_slots', 'is_active', 'is_primary'];

    protected $hidden = ['api_key', 'refresh_token'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'refresh_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'organization_id' => 'integer',
            'free_slots' => 'integer',
            'is_active' => 'boolean',
            'is_primary' => 'boolean',
        ];
    }

    /** Conta autorizada pelo cliente (OAuth): renova o token sozinha. */
    public function isOAuth(): bool
    {
        return $this->refresh_token !== null && $this->refresh_token !== '';
    }

    /** Conta do operador (pool compartilhado) — as do cliente têm organization_id. */
    public function scopeDoOperador($q)
    {
        return $q->whereNull('organization_id');
    }

    /** Conta própria ativa de uma organização (no máximo uma). */
    public static function daOrganizacao(?int $orgId): ?self
    {
        return $orgId ? static::where('organization_id', $orgId)->where('is_active', true)->orderByDesc('id')->first() : null;
    }

    public function profiles(): HasMany
    {
        return $this->hasMany(Profile::class)->withoutGlobalScopes();
    }
}
