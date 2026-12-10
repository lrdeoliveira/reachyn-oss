<?php

namespace Tests\Feature;

use App\Models\Draft;
use App\Models\Tenant;
use App\Scopes\TenantScope;
use App\Services\PublishService;
use App\Services\ZernioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** 🤖 Selo de IA chega ao Zernio no campo de cada rede e o sinal de publicação é registrado. */
class PublicarSeloIaTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
    }

    private function publica(array $media, array $publish, callable $confere): Draft
    {
        $zernio = \Mockery::mock(ZernioService::class);
        $zernio->shouldReceive('listAccounts')->andReturn([['platform' => 'youtube', '_id' => 'yt'], ['platform' => 'linkedin', '_id' => 'li']]);
        $zernio->shouldReceive('createPost')->twice()->withArgs($confere)->andReturn(['ok' => true, 'id' => 'p1', 'url' => null]);
        $d = Draft::factory()->create([
            'tenant_id' => $this->marca->id,
            'texts' => ['youtube' => 'Vídeo novo', 'linkedin' => 'Post editado à mão'],
            'texts_meta' => ['linkedin' => ['gerado' => md5('Post como a IA escreveu'), 'flags' => ['confira os fatos: “37%” não aparece nas fontes escolhidas']]],
            'media' => $media,
            'publish' => ['platforms' => ['youtube', 'linkedin']] + $publish,
        ]);
        (new PublishService($zernio))->publishDraft($d);

        return $d;
    }

    public function test_video_gerado_leva_o_selo_so_onde_a_rede_aceita(): void
    {
        $vistos = [];
        $this->publica([['kind' => 'video', 'url' => 'https://s3.exemplo/v.mp4', 'model' => 'Vídeo com som']], [],
            function ($plat, $acc, $content, $title, $media, $now, $data) use (&$vistos) {
                $vistos[$plat] = $data;

                return true;
            });
        $this->assertSame(['containsSyntheticMedia' => true], $vistos['youtube']);
        $this->assertSame([], $vistos['linkedin']); // LinkedIn não tem campo

        $sinais = DB::table('sinais_de_uso')->where('evento', 'publicado')->get()->keyBy(fn ($s) => json_decode($s->dados, true)['rede']);
        $this->assertCount(2, $sinais);
        $li = json_decode($sinais['linkedin']->dados, true);
        $this->assertTrue($li['texto_editado']);
        $this->assertTrue($li['aviso_fatos']);
        $this->assertFalse($li['selo_ia']);
        $this->assertTrue(json_decode($sinais['youtube']->dados, true)['selo_ia']);
    }

    public function test_cliente_desmarca_o_selo(): void
    {
        $this->publica([['kind' => 'video', 'url' => 'https://s3.exemplo/v.mp4', 'model' => 'x']], ['ai_label' => false],
            fn ($plat, $acc, $content, $title, $media, $now, $data) => ! isset($data['containsSyntheticMedia']));
    }

    public function test_upload_proprio_sem_modelo_nao_leva_selo_automatico(): void
    {
        $this->publica([['kind' => 'video', 'url' => 'https://s3.exemplo/v.mp4', 'origin' => 'upload']], [],
            fn ($plat, $acc, $content, $title, $media, $now, $data) => ! isset($data['containsSyntheticMedia']));
    }
}
