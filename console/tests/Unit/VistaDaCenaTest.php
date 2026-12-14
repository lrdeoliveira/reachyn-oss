<?php

namespace Tests\Unit;

use App\Models\Character;
use App\Services\ModelSheetService;
use App\Support\VistaDaCena;
use Tests\TestCase;

/** Vista do personagem que a cena pede (costas, perfil, 3/4) — ver App\Support\VistaDaCena. */
class VistaDaCenaTest extends TestCase
{
    private const VISTAS = [
        'front' => 'https://m.test/frente.png', 'front_left' => 'https://m.test/34.png', 'left' => 'https://m.test/perfil.png',
        'back_left' => 'https://m.test/costas34.png', 'back' => 'https://m.test/costas.png',
    ];

    public function test_le_o_pedido_de_angulo_em_portugues_e_ingles(): void
    {
        $this->assertSame('costas', VistaDaCena::pedido('Ela caminha de costas pela praia'));
        $this->assertSame('costas', VistaDaCena::pedido('a woman seen from behind, walking into the fog'));
        $this->assertSame('perfil', VistaDaCena::pedido('Close de perfil, olhando o horizonte'));
        $this->assertSame('perfil', VistaDaCena::pedido('side view of the boy running'));
        $this->assertSame('tres_quartos', VistaDaCena::pedido('three-quarter shot of the chef'));
        $this->assertSame('costas_34', VistaDaCena::pedido('over-the-shoulder shot looking at the city'));
    }

    public function test_palavra_solta_nao_vira_pedido_de_angulo(): void
    {
        $this->assertNull(VistaDaCena::pedido('woman with her hair tied back, smiling at the camera'));
        $this->assertNull(VistaDaCena::pedido('Ele está ao lado da mesa, de frente para a câmera'));
        $this->assertNull(VistaDaCena::pedido(''));
    }

    public function test_escolhe_a_vista_guardada_e_cai_na_alternativa(): void
    {
        $this->assertSame('https://m.test/costas.png', VistaDaCena::url(self::VISTAS, 'de costas'));
        $this->assertSame('https://m.test/costas34.png', VistaDaCena::url(self::VISTAS, 'over the shoulder'));
        // perfil direito não existe, esquerdo existe
        $this->assertSame('https://m.test/perfil.png', VistaDaCena::url(self::VISTAS, 'in profile'));
        // sem a vista pedida e sem alternativa → nada (a cena segue só com a base)
        $this->assertNull(VistaDaCena::url(['front' => 'https://m.test/f.png'], 'de costas'));
        $this->assertNull(VistaDaCena::url(null, 'de costas'));
        $this->assertNull(VistaDaCena::url(self::VISTAS, 'retrato de frente sorrindo'));
    }

    public function test_personagem_devolve_a_vista_da_cena(): void
    {
        $c = new Character(['name' => 'Ana', 'views' => self::VISTAS]);
        $this->assertSame('https://m.test/costas.png', $c->vistaPara('Ana vista de trás'));
        $this->assertNull((new Character(['name' => 'Bia']))->vistaPara('de costas'));
    }

    public function test_vistas_do_turnaround_seguem_a_ordem_dos_shots(): void
    {
        $svc = app(ModelSheetService::class);
        $urls = ['f', '', 'l', 'bl', 'b', 'br', 'r', 'fr', 'top', 'bottom'];
        $v = $svc->viewsFromUrls('angles', $urls);
        $this->assertSame('f', $v['front']);
        $this->assertArrayNotHasKey('front_left', $v); // shot que falhou não vira vista
        $this->assertSame('b', $v['back']);
        $this->assertSame('r', $v['right']);
        $this->assertSame([], $svc->viewsFromUrls('head', $urls));
        $this->assertCount(10, ModelSheetService::ANGLE_VIEWS);
    }

    public function test_ordem_das_vistas_bate_com_os_shots_do_turnaround(): void
    {
        $c = new Character(['name' => 'Ana', 'style' => 'realista', 'base_url' => 'https://m.test/base.png']);
        $shots = app(ModelSheetService::class)->groups($c, null, 'pt-BR', 'angles')['angles']['shots'];
        $this->assertCount(count(ModelSheetService::ANGLE_VIEWS), $shots);
        $this->assertStringContainsString('FRENTE', $shots[0]['label']);
        $this->assertStringContainsString('COSTAS', $shots[array_search('back', ModelSheetService::ANGLE_VIEWS, true)]['label']);
        $this->assertStringContainsString('PERFIL ESQUERDO', $shots[array_search('left', ModelSheetService::ANGLE_VIEWS, true)]['label']);
    }
}
