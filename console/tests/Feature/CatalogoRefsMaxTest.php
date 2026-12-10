<?php

namespace Tests\Feature;

use App\Http\Resources\GenModelResource;
use App\Models\GenModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * O catálogo tem que DIZER quantas referências cada motor aceita. O front filtra por `refs_max`
 * (Editar com texto da Galeria, Auto da aba Imagem, prancha do Sprite) e o campo nunca era
 * emitido: o Editar com texto ficava com "Nenhum motor de edição" (auditoria de 2026-12-05).
 */
class CatalogoRefsMaxTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalogo_emite_refs_max_e_premium(): void
    {
        $comRef = GenModel::factory()->create([
            'slug' => 'img-com-ref', 'kind' => 'image', 'provider' => 'cli-bridge', 'is_active' => true,
            'capabilities' => ['refs' => true, 'refs_max' => 1],
        ]);
        $soTexto = GenModel::factory()->create([
            'slug' => 'img-so-texto', 'kind' => 'image', 'provider' => 'cli-bridge', 'is_active' => true,
            'capabilities' => ['refs' => false],
        ]);
        $veo = GenModel::factory()->create([
            'slug' => 'vid-veo', 'kind' => 'video', 'provider' => 'google', 'is_active' => true,
            'capabilities' => ['veo' => true],
        ]);

        $out = fn (GenModel $m) => (new GenModelResource($m))->toArray(Request::create('/'));

        $this->assertSame(1, $out($comRef)['refs_max']);
        $this->assertSame(0, $out($soTexto)['refs_max']);
        $this->assertFalse($out($comRef)['premium']);
        $this->assertTrue($out($veo)['premium']);
        $this->assertSame(1, $out($veo)['refs_max']);
    }
}
