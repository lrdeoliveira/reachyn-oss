<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Um vídeo conduzido pelo piloto, do tema à publicação. Os estados e o que cada um significa
 * estão em App\Support\Piloto\Estados.
 *
 * @property array<int,array<string,mixed>>|null $roteiro
 * @property array<string,mixed>|null $dados
 * @property list<array<string,mixed>>|null $historico
 * @property CarbonInterface|null $agendada_para
 * @property CarbonInterface|null $arquivada_em
 */
class PilotoRodada extends Model
{
    use BelongsToTenant;

    protected $table = 'piloto_rodadas';

    protected $fillable = [
        'tenant_id', 'piloto_id', 'estado', 'tema', 'roteiro', 'dados', 'tentativas', 'gasto', 'erro', 'agendada_para', 'historico', 'arquivada_em',
    ];

    protected function casts(): array
    {
        return [
            'roteiro' => 'array', 'dados' => 'array', 'historico' => 'array', 'agendada_para' => 'datetime', 'arquivada_em' => 'datetime',
            'tentativas' => 'integer', 'gasto' => 'integer',
        ];
    }

    /** Eventos guardados por peça (os mais antigos saem primeiro). */
    public const HISTORICO_MAX = 80;

    /**
     * Eventos à espera da próxima gravação (ver anotar()).
     *
     * @var list<array<string,mixed>>
     */
    private array $eventosPendentes = [];

    /**
     * Linha do tempo automática: toda gravação pelo model que muda a etapa, traz erro novo ou
     * aumenta o gasto vira um evento. Decisões do dono gravadas por UPDATE direto (portões
     * atômicos no PilotoController) entram por registrar().
     *
     * Revisão 6 (achado 04): numa rodada que já existe, o save NUNCA regrava o histórico a partir
     * da cópia em memória — ela pode estar velha (outra operação registrou uma decisão no meio).
     * Os eventos novos são acrescentados depois do save, sob trava, relendo o histórico do banco.
     */
    protected static function booted(): void
    {
        static::saving(function (self $r) {
            $eventos = [];
            if (! $r->exists) {
                $eventos[] = ['tipo' => 'estado', 'para' => $r->estado, 'texto' => 'Peça aberta'];
            } elseif ($r->isDirty('estado')) {
                $eventos[] = ['tipo' => 'estado', 'de' => $r->getOriginal('estado'), 'para' => $r->estado];
            }
            if ($r->isDirty('erro') && filled($r->erro)) {
                $eventos[] = ['tipo' => 'erro', 'texto' => mb_substr((string) $r->erro, 0, 300)];
            }
            $antes = (int) $r->getOriginal('gasto');
            if ($r->exists && $r->isDirty('gasto') && (int) $r->gasto > $antes) {
                $eventos[] = ['tipo' => 'gasto', 'creditos' => (int) $r->gasto - $antes];
            }
            $eventos = array_merge($r->eventosPendentes, $eventos);
            $r->eventosPendentes = [];
            if (! $r->exists) {
                foreach ($eventos as $e) {
                    $r->historico = self::comEvento($r->historico, $e);
                }

                return;
            }
            // Linha que já existe: o histórico em memória não vai para o banco.
            if ($r->isDirty('historico')) {
                $r->historico = $r->getOriginal('historico');
            }
            $r->eventosPendentes = $eventos;
        });
        static::saved(function (self $r) {
            $eventos = $r->eventosPendentes;
            $r->eventosPendentes = [];
            if ($eventos === []) {
                return;
            }
            $r->historico = self::registrarVarios((int) $r->id, $eventos);
            $r->syncOriginalAttribute('historico');
        });
    }

    /**
     * Guarda um evento para entrar no histórico na próxima gravação desta rodada (sem regravar a
     * cópia em memória).
     *
     * @param  array<string,mixed>  $evento
     */
    public function anotar(array $evento): void
    {
        $this->eventosPendentes[] = $evento;
    }

    /**
     * @param  list<array<string,mixed>>|null  $historico
     * @param  array<string,mixed>  $evento
     * @return list<array<string,mixed>>
     */
    public static function comEvento(?array $historico, array $evento): array
    {
        $h = array_values($historico ?? []);
        $h[] = ['em' => now()->utc()->toIso8601String()] + $evento;

        return array_values(array_slice($h, -self::HISTORICO_MAX));
    }

    /**
     * Acrescenta um evento sob trava, sem passar pelos eventos do model (para quem grava a
     * rodada por UPDATE direto).
     *
     * @param  array<string,mixed>  $evento
     */
    public static function registrar(int $id, array $evento): void
    {
        self::registrarVarios($id, [$evento]);
    }

    /**
     * Acrescenta eventos relendo o histórico do banco sob trava (FOR UPDATE).
     *
     * @param  list<array<string,mixed>>  $eventos
     * @return list<array<string,mixed>> o histórico como ficou
     */
    public static function registrarVarios(int $id, array $eventos): array
    {
        return DB::transaction(function () use ($id, $eventos) {
            $atual = self::withoutGlobalScopes()->lockForUpdate()->find($id);
            if (! $atual) {
                return [];
            }
            $h = $atual->historico;
            foreach ($eventos as $e) {
                $h = self::comEvento($h, $e);
            }
            self::withoutGlobalScopes()->where('id', $id)->update(['historico' => json_encode($h)]);

            return $h;
        });
    }

    /**
     * Peças que aparecem na tela e nos contadores (as arquivadas pelo "Limpar peças" ficam de fora).
     * Quem decide "tema já feito" e gasto da semana NÃO usa este filtro.
     *
     * @param  Builder<PilotoRodada>  $q
     */
    public function scopeVisiveis(Builder $q): void
    {
        $q->whereNull('arquivada_em');
    }

    /** @return BelongsTo<Piloto, $this> */
    public function piloto(): BelongsTo
    {
        return $this->belongsTo(Piloto::class);
    }
}
