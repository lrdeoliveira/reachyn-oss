<?php

namespace App\Support\Piloto;

/** A aprovação do pacote falhou no meio: desfaz a transação inteira (revisão 8, B4). */
final class PacoteRecusado extends \RuntimeException
{
    public function __construct(string $mensagem, public readonly int $status = 422)
    {
        parent::__construct($mensagem);
    }
}
