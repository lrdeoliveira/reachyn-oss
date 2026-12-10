<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Dono de um job do motor hospedado de sprites. O motor não conhece tenant (uma chave para
 * todas as marcas); é este registro que impede uma marca de ver ou baixar o job de outra.
 *
 * @property int $tenant_id
 * @property string $job_id
 */
class SpriteJob extends Model
{
    use BelongsToTenant;

    protected $fillable = ['tenant_id', 'job_id'];
}
