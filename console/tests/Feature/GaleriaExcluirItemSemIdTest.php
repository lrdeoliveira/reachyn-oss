<?php

namespace Tests\Feature;

use App\Models\Draft;
use App\Models\MidiaApagada;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Galeria: item antigo gravado SEM `id` no media do rascunho (caso real 2026-12-05,
 * incidente-anterior). A listagem dá a ele um id sintético "url:<md5>" e a
 * exclusão precisa casar por esse id — antes respondia 200 sem apagar e o item voltava.
 */
class GaleriaExcluirItemSemIdTest extends TestCase
{
    use RefreshDatabase;

    private User $cliente;

    private Tenant $marca;

    protected function setUp(): void
    {
        parent::setUp();
        $this->marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create([
            'tenant_id' => $this->marca->id,
            'organization_id' => $this->marca->organization_id,
            'role' => 'client',
        ]);
    }

    public function test_item_sem_id_e_excluido_pelo_id_sintetico(): void
    {
        $url = 'https://exemplo.test/fora-do-storage.jpg'; // fora do nosso storage: não tenta apagar objeto
        $d = Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'antigo', 'media' => [
            ['kind' => 'image', 'url' => $url],
            ['id' => 'fica-1', 'kind' => 'image', 'url' => 'https://exemplo.test/outra.jpg'],
        ]]);

        $this->actingAs($this->cliente)
            ->deleteJson('/api/media/item', ['draft_id' => $d->id, 'id' => 'url:'.md5($url)])
            ->assertOk();

        $this->assertSame(['fica-1'], array_column($d->fresh()->media, 'id'));
    }

    public function test_item_apagado_vai_para_a_lixeira_e_volta(): void
    {
        Storage::fake('media');
        config(['filesystems.disks.media.url' => 'https://s3.example.com/public']);
        $base = rtrim((string) config('filesystems.disks.media.url'), '/');
        Storage::disk('media')->put('reachyn/videos/filme.mp4', 'x');
        $url = $base.'/reachyn/videos/filme.mp4';
        $d = Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'meu filme', 'media' => [
            ['id' => 'f1', 'kind' => 'video', 'url' => $url, 'model' => 'vid-x'],
        ]]);
        $api = $this->actingAs($this->cliente);

        // Apagar tira da Galeria, guarda na lixeira e NÃO apaga o arquivo.
        $id = $api->deleteJson('/api/media/item', ['draft_id' => $d->id, 'id' => 'f1'])->assertOk()->assertJson(['dias' => 30])->json('lixeira_id');
        $this->assertSame([], $d->fresh()->media);
        Storage::disk('media')->assertExists('reachyn/videos/filme.mp4');
        $api->getJson('/api/media/lixeira')->assertOk()->assertJsonPath('items.0.id', $id)
            ->assertJsonPath('items.0.url', $url)->assertJsonPath('items.0.keyword', 'meu filme');

        // Restaurar devolve o item inteiro ao rascunho de origem.
        $api->postJson('/api/media/lixeira/restaurar', ['id' => $id])->assertOk()->assertJson(['draft_id' => $d->id]);
        $this->assertSame([['id' => 'f1', 'kind' => 'video', 'url' => $url, 'model' => 'vid-x']], $d->fresh()->media);
        $api->getJson('/api/media/lixeira')->assertOk()->assertJsonCount(0, 'items');

        // Rascunho de origem apagado: o item volta num rascunho novo.
        $id = $api->deleteJson('/api/media/item', ['draft_id' => $d->id, 'id' => 'f1'])->json('lixeira_id');
        $d->delete();
        $novo = $api->postJson('/api/media/lixeira/restaurar', ['id' => $id])->assertOk()->json('draft_id');
        $this->assertNotSame($d->id, $novo);
        $this->assertSame($url, Draft::findOrFail($novo)->media[0]['url']);

        // Apagar da lixeira é de vez: some o registro e o arquivo. Outra marca não alcança.
        $id = $api->deleteJson('/api/media/item', ['draft_id' => $novo, 'id' => 'f1'])->json('lixeira_id');
        $api->deleteJson('/api/media/lixeira', [])->assertStatus(422);
        $api->deleteJson('/api/media/lixeira', ['id' => $id + 999])->assertStatus(404);
        $api->deleteJson('/api/media/lixeira', ['id' => $id])->assertOk()->assertJson(['apagados' => 1]);
        Storage::disk('media')->assertMissing('reachyn/videos/filme.mp4');
    }

    public function test_limpeza_remove_so_o_que_venceu(): void
    {
        Storage::fake('media');
        $novo = MidiaApagada::create(['tenant_id' => $this->marca->id, 'item' => ['kind' => 'image', 'url' => 'https://exemplo.test/a.jpg'], 'apagado_em' => now()->subDays(29)]);
        $velho = MidiaApagada::create(['tenant_id' => $this->marca->id, 'item' => ['kind' => 'image', 'url' => 'https://exemplo.test/b.jpg'], 'apagado_em' => now()->subDays(31)]);
        $this->artisan('reachyn:lixeira-limpar')->assertSuccessful();
        $this->assertNotNull(MidiaApagada::withoutGlobalScopes()->find($novo->id));
        $this->assertNull(MidiaApagada::withoutGlobalScopes()->find($velho->id));
    }

    public function test_ultimo_quadro_do_video_entra_na_galeria(): void
    {
        config(['filesystems.disks.media.url' => 'https://s3.example.com/public', 'services.ffmpeg.url' => 'http://ffmpeg.test']);
        $video = 'https://s3.example.com/public/reachyn/videos/cena.mp4';
        $quadro = 'https://s3.example.com/public/reachyn/images/fim.jpg';
        Http::fake(['ffmpeg.test/last-frame' => Http::response(['url' => $quadro])]);
        $d = Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'cena', 'media' => [['id' => 'v1', 'kind' => 'video', 'url' => $video]]]);
        $api = $this->actingAs($this->cliente);

        $api->postJson('/api/media/ultimo-quadro', ['url' => $video, 'draft_id' => $d->id])->assertOk()->assertJson(['url' => $quadro]);
        $midia = $d->fresh()->media;
        $this->assertCount(2, $midia);
        $this->assertSame(['image', $quadro, 'ultimo-quadro'], [$midia[1]['kind'], $midia[1]['url'], $midia[1]['origem']]);
        Http::assertSent(fn ($req) => $req['video_url'] === $video);

        // Vídeo de fora do acervo, ou que não é deste rascunho, é recusado sem chamar o serviço.
        Http::fake();
        $api->postJson('/api/media/ultimo-quadro', ['url' => 'https://exemplo.test/x.mp4', 'draft_id' => $d->id])->assertStatus(422);
        $api->postJson('/api/media/ultimo-quadro', ['url' => $quadro, 'draft_id' => $d->id])->assertStatus(422);
        Http::assertNothingSent();
    }

    public function test_id_que_nao_existe_devolve_404_e_nao_mexe(): void
    {
        $d = Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'x', 'media' => [
            ['id' => 'a', 'kind' => 'image', 'url' => 'https://exemplo.test/a.jpg'],
        ]]);

        $this->actingAs($this->cliente)
            ->deleteJson('/api/media/item', ['draft_id' => $d->id, 'id' => ''])
            ->assertStatus(404);

        $this->assertCount(1, $d->fresh()->media);
    }
}
