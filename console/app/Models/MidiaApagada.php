<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Item de mídia na lixeira da Galeria: saiu do rascunho, o arquivo continua no storage, e some de
 * vez depois de DIAS dias (comando reachyn:lixeira-limpar) ou quando o dono apaga daqui.
 *
 * @property array<string,mixed> $item
 * @property Carbon|null $apagado_em
 */
class MidiaApagada extends Model
{
    use BelongsToTenant;

    /** Quantos dias um item fica na lixeira antes de sumir de vez. */
    public const DIAS = 30;

    protected $table = 'midia_apagada';

    protected $fillable = ['tenant_id', 'draft_id', 'keyword', 'item', 'apagado_em'];

    protected function casts(): array
    {
        return ['item' => 'array', 'apagado_em' => 'datetime'];
    }
}
