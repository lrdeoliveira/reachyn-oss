<?php

namespace Tests\Feature;

use App\Models\Draft;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 🎞️ O vídeo completo era o único item da galeria sem "quem gerou" (relato do dono em
 * 2026-12-09): o filme junta quadros de um modelo de imagem e clipes de um modelo de vídeo, e
 * nenhum dos dois era gravado nele. Aqui fica travado que o carimbo vem das peças, que a galeria
 * entrega os dois campos, e que a mídia adotada/enviada não entra mais sem ficha.
 */
class FichaDoFilmeNaGaleriaTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://s3.exemplo.test/public/reachyn';

    private Tenant $marca;

    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create([
            'tenant_id' => $this->marca->id,
            'organization_id' => $this->marca->organization_id,
            'role' => 'client',
        ]);
        config(['filesystems.disks.media.url' => 'https://s3.exemplo.test/public']);
    }

    private function peca(Tenant $t, string $kind, string $arquivo, ?string $model): void
    {
        Draft::factory()->create(['tenant_id' => $t->id, 'media' => [array_filter(
            ['id' => uniqid(), 'kind' => $kind, 'url' => self::BASE.'/'.$arquivo, 'model' => $model],
        )]]);
    }

    public function test_carimbo_do_filme_vem_das_pecas_sem_repetir(): void
    {
        $this->peca($this->marca, 'video', 'clip/a.mp4', 'Hailuo 2.3');
        $this->peca($this->marca, 'video', 'clip/b.mp4', 'Hailuo 2.3');
        $this->peca($this->marca, 'video', 'clip/c.mp4', 'Wan 2.2');
        $this->peca($this->marca, 'image', 'image/q1.png', 'Nano Banana');
        $this->peca($this->marca, 'image', 'image/q2.png', null); // upload: não tem motor

        $c = Draft::carimboDoFilme(
            $this->marca->id,
            [self::BASE.'/clip/a.mp4', self::BASE.'/clip/b.mp4', self::BASE.'/clip/c.mp4'],
            [self::BASE.'/image/q1.png', self::BASE.'/image/q2.png', self::BASE.'/image/nao-existe.png'],
        );

        $this->assertSame(['model' => 'Hailuo 2.3 + Wan 2.2', 'image_model' => 'Nano Banana'], $c);
    }

    public function test_carimbo_nao_le_peca_de_outra_marca_nem_inventa(): void
    {
        $outra = Tenant::factory()->create();
        $this->peca($outra, 'video', 'clip/a.mp4', 'Motor Alheio');

        $this->assertSame([], Draft::carimboDoFilme($this->marca->id, [self::BASE.'/clip/a.mp4'], []));
    }

    public function test_acha_a_peca_mesmo_com_host_antigo_na_url(): void
    {
        $this->peca($this->marca, 'video', 'clip/a.mp4', 'Hailuo 2.3');

        $m = Draft::itemPorUrl($this->marca->id, 'https://tunel-velho.test/public/reachyn/clip/a.mp4');

        $this->assertSame('Hailuo 2.3', $m['model'] ?? null);
    }

    public function test_galeria_entrega_os_dois_modelos_duracao_e_origem(): void
    {
        Draft::factory()->create(['tenant_id' => $this->marca->id, 'media' => [
            ['id' => 'f1', 'kind' => 'video', 'url' => self::BASE.'/film/f.mp4', 'style' => 'filme',
                'model' => 'Hailuo 2.3', 'image_model' => 'Nano Banana', 'dur' => 46.0, 'fps' => 30.0],
            ['id' => 'u1', 'kind' => 'video', 'url' => self::BASE.'/uploads/video_1.mp4', 'origin' => 'upload'],
        ]]);

        $itens = collect($this->actingAs($this->cliente)->getJson('/api/media/list')->assertOk()->json('items'))->keyBy('id');

        $this->assertSame('Nano Banana', $itens['f1']['image_model']);
        $this->assertSame('Hailuo 2.3', $itens['f1']['model']);
        $this->assertEquals(46.0, $itens['f1']['dur']);
        $this->assertSame('upload', $itens['u1']['origin']);
        $this->assertNull($itens['u1']['model'], 'arquivo enviado não ganha motor inventado');
    }

    public function test_midia_adotada_leva_a_ficha_do_original(): void
    {
        Draft::factory()->create(['tenant_id' => $this->marca->id, 'media' => [
            ['id' => 'o1', 'kind' => 'video', 'url' => self::BASE.'/film/f.mp4', 'style' => 'filme',
                'model' => 'Hailuo 2.3', 'image_model' => 'Nano Banana', 'w' => 1080, 'h' => 1920, 'bytes' => 9000, 'dur' => 46.0],
        ]]);
        $d = Draft::factory()->create(['tenant_id' => $this->marca->id]);

        $this->actingAs($this->cliente)->postJson('/api/studio/adopt', ['draftId' => $d->id, 'url' => self::BASE.'/film/f.mp4'])->assertOk();

        $m = $d->fresh()->media[0];
        $this->assertSame(['Hailuo 2.3', 'Nano Banana', 1080, 9000], [$m['model'], $m['image_model'], $m['w'], $m['bytes']]);
    }

    public function test_galeria_entrega_pendente_e_aviso_do_acabamento(): void
    {
        Draft::factory()->create(['tenant_id' => $this->marca->id, 'media' => [
            ['id' => 'p1', 'kind' => 'video', 'url' => self::BASE.'/clip/p.mp4', 'pendente' => ['acabamento'], 'aviso' => 'O acabamento (acabamento) não terminou; a mídia original foi mantida.'],
            ['id' => 'p2', 'kind' => 'video', 'url' => self::BASE.'/clip/q.mp4'],
        ]]);

        $itens = collect($this->actingAs($this->cliente)->getJson('/api/media/list')->assertOk()->json('items'))->keyBy('id');

        $this->assertSame(['acabamento'], $itens['p1']['pendente']);
        $this->assertStringContainsString('original foi mantida', $itens['p1']['aviso']);
        $this->assertNull($itens['p2']['pendente']);
    }
}
