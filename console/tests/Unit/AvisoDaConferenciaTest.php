<?php

namespace Tests\Unit;

use App\Http\Controllers\Api\StudioController;
use PHPUnit\Framework\TestCase;

/** 👂 A frase que o cliente lê quando a conferência do Whisper reprova a narração (2026-12-12). */
class AvisoDaConferenciaTest extends TestCase
{
    public function test_aprovada_ou_sem_conferencia_nao_avisa(): void
    {
        $this->assertNull(StudioController::avisoDaConferencia(null));
        $this->assertNull(StudioController::avisoDaConferencia(['ok' => true, 'nota' => 1]));
    }

    public function test_trecho_em_outro_idioma_vira_frase_legivel(): void
    {
        $a = StudioController::avisoDaConferencia(['ok' => false, 'motivo' => 'trecho em en aos 4.4s']);
        $this->assertSame('Ouça antes de usar: um trecho saiu em outro idioma (en), perto de 4.4 s. Já geramos de novo uma vez e o problema continuou.', $a);
    }

    public function test_idioma_errado_e_fala_diferente(): void
    {
        $this->assertStringContainsString('outro idioma (en)', (string) StudioController::avisoDaConferencia(['ok' => false, 'motivo' => 'idioma: esperado pt, ouvido en']));
        $this->assertStringContainsString('não bate com o texto', (string) StudioController::avisoDaConferencia(['ok' => false, 'motivo' => 'fala diferente do roteiro (nota 0.41)']));
    }
}
