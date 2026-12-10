<?php

namespace App\Jobs\Concerns;

use App\Jobs\Middleware\ParaSeCancelada;

/** Job de geração ligado a um rascunho: o usuário pode cancelar pela Central de tarefas. */
trait CancelavelPeloUsuario
{
    /** @return array<int, object> */
    public function middleware(): array
    {
        return [new ParaSeCancelada];
    }

    /** Para o job que já estava rodando quando o cancelamento chegou: o resultado deve ser jogado fora? */
    protected function canceladaPeloUsuario(): bool
    {
        return ParaSeCancelada::foiCancelado($this);
    }
}
