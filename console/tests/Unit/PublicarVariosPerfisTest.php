<?php

namespace Tests\Unit;

use App\Services\PublishService;
use PHPUnit\Framework\TestCase;

/**
 * 🔌 Vários perfis: rede sem conta num perfil não é falha quando outro perfil escolhido a tem.
 * Caso real (2026-12-07): Instagram num perfil, LinkedIn no outro → saía "Publicado em parte"
 * com as duas redes no ar.
 */
class PublicarVariosPerfisTest extends TestCase
{
    public function test_rede_entregue_em_outro_perfil_nao_conta_como_falha(): void
    {
        $out = PublishService::semFalsaFalhaDeConexao([
            ['platform' => 'instagram', 'ok' => true, 'profile' => 'A'],
            ['platform' => 'linkedin', 'ok' => false, 'detail' => 'conta não conectada', 'unconnected' => true, 'profile' => 'A'],
            ['platform' => 'instagram', 'ok' => false, 'detail' => 'conta não conectada', 'unconnected' => true, 'profile' => 'B'],
            ['platform' => 'linkedin', 'ok' => true, 'profile' => 'B'],
        ]);

        $this->assertCount(2, $out);
        $this->assertSame([['instagram', 'A'], ['linkedin', 'B']], array_map(fn ($r) => [$r['platform'], $r['profile']], $out));
        $this->assertSame(\App\Support\Esteira::PUBLICADO, \App\Support\Esteira::desfecho($out));
    }

    public function test_rede_sem_conta_em_nenhum_perfil_avisa_uma_vez_so(): void
    {
        $out = PublishService::semFalsaFalhaDeConexao([
            ['platform' => 'instagram', 'ok' => true, 'profile' => 'A'],
            ['platform' => 'tiktok', 'ok' => false, 'detail' => 'conta não conectada', 'unconnected' => true, 'profile' => 'A'],
            ['platform' => 'tiktok', 'ok' => false, 'detail' => 'conta não conectada', 'unconnected' => true, 'profile' => 'B'],
        ]);

        $this->assertCount(2, $out);
        $this->assertSame('tiktok', $out[1]['platform']);
        $this->assertFalse($out[1]['ok']);
        $this->assertArrayNotHasKey('unconnected', $out[1]);
        $this->assertSame(\App\Support\Esteira::PARCIAL, \App\Support\Esteira::desfecho($out));
    }

    public function test_falha_real_de_envio_em_um_perfil_continua_aparecendo(): void
    {
        $out = PublishService::semFalsaFalhaDeConexao([
            ['platform' => 'instagram', 'ok' => false, 'detail' => 'mídia recusada', 'profile' => 'A'],
            ['platform' => 'instagram', 'ok' => false, 'detail' => 'conta não conectada', 'unconnected' => true, 'profile' => 'B'],
        ]);

        $this->assertCount(1, $out);
        $this->assertSame('mídia recusada', $out[0]['detail']);
    }

    public function test_um_perfil_so_mantem_o_aviso_de_conta_nao_conectada(): void
    {
        $out = PublishService::semFalsaFalhaDeConexao([
            ['platform' => 'linkedin', 'ok' => false, 'detail' => 'conta não conectada', 'unconnected' => true, 'profile' => 'A'],
        ]);

        $this->assertCount(1, $out);
        $this->assertSame('conta não conectada', $out[0]['detail']);
    }
}
