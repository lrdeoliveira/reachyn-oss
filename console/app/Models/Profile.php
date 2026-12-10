<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Perfil de publicação = 1 profile do Zernio (conjunto de contas conectadas) dentro de um tenant.
 * Um tenant tem N perfis; o publish seleciona 1..N pra postar de uma vez. O perfil `is_default`
 * espelha tenants.zernio_profile_id (retrocompat com os fluxos single-profile).
 *
 * @property array<array-key,mixed>|null $canal arquivo do canal (ver App\Support\CanalDoPerfil)
 */
class Profile extends Model
{
    use BelongsToTenant; // global scope tenant_id + auto-fill no creating + relação tenant()

    // zernio_key_id: a conta Zernio onde o profile existe (NULL = a chave original). Ver ZernioKey.
    // narracao_vel_*: velocidade da voz por formato (NULL = padrão de config/narracao.php).
    protected $fillable = ['tenant_id', 'name', 'zernio_profile_id', 'zernio_key_id', 'is_default', 'narracao_vel_curto', 'narracao_vel_longo', 'canal'];

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'canal' => 'array'];
    }
}
