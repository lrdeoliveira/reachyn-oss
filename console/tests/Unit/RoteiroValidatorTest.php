<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\RoteiroValidator;
use PHPUnit\Framework\TestCase;

final class RoteiroValidatorTest extends TestCase
{
    public function test_validar_cenas_vox_valido(): void
    {
        $cenas = [
            ['clip_url' => 'https://media.example.com/a.mp4', 'script' => 'O custo caiu pela metade.'],
            ['clip_url' => 'https://media.example.com/b.mp4', 'image_b_url' => 'https://media.example.com/b.jpg', 'script' => 'Resultado final pronto.'],
        ];

        $issues = RoteiroValidator::validarCenasVox($cenas, true);
        $this->assertSame([], RoteiroValidator::blockers($issues));
    }

    public function test_validar_cenas_vox_detecta_blockers_por_cena(): void
    {
        $cenas = [
            ['clip_url' => 'ftp://invalido/a.mp4', 'script' => 'ok'],
            ['clip_url' => 'https://media.example.com/b.mp4', 'script' => '', 'caption' => ''],
        ];

        $blockers = RoteiroValidator::blockers(RoteiroValidator::validarCenasVox($cenas, true));
        $this->assertCount(2, $blockers);
        $this->assertSame(1, $blockers[0]['sceneIndex']);
        $this->assertSame('clip_url_invalid', $blockers[0]['code']);
        $this->assertSame(2, $blockers[1]['sceneIndex']);
        $this->assertSame('script_missing', $blockers[1]['code']);
    }

    public function test_revisar_conformidade_nunca_diga_e_estrutura(): void
    {
        $falas = [
            'Olá pessoal, hoje temos uma promessa milagrosa.',
            'O processo entrega resultado consistente.',
            'A mudança funciona muito bem, mas depende do contexto.',
        ];

        $res = RoteiroValidator::revisarConformidade($falas, ['promessa milagrosa', 'barato'], 200);
        $this->assertFalse($res['ok']);
        $this->assertCount(1, $res['blockers']);
        $this->assertSame('forbidden_term', $res['blockers'][0]['code']);
        $this->assertSame(1, $res['blockers'][0]['sceneIndex']);

        $warningCodes = array_column($res['warnings'], 'code');
        $this->assertContains('weak_opening', $warningCodes);
        $this->assertContains('weak_closing', $warningCodes);
    }

    public function test_revisar_conformidade_sem_falso_positivo_em_substring(): void
    {
        $falas = [
            'A plataforma acelerou o fluxo em 3x.',
            'Entrega concluída no prazo.',
        ];

        $res = RoteiroValidator::revisarConformidade($falas, ['caro', 'lixo'], 260);
        $this->assertTrue($res['ok']);
        $this->assertSame([], $res['blockers']);
    }
}
