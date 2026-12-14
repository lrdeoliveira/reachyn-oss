<?php

namespace Tests\Feature;

use App\Http\Resources\GenModelResource;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Services\GenerationKeys;
use App\Support\GenPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class HiggsfieldModelsTest extends TestCase
{
    use RefreshDatabase;

    private const SLUGS = [
        'img-higgsfield-soul-2', 'img-higgsfield-qwen-3',
        'vid-higgsfield-seedance-25', 'vid-higgsfield-kling-3-pro', 'vid-higgsfield-hailuo-23',
    ];

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();
        $marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        $this->operador = User::factory()->create([
            'tenant_id' => $marca->id,
            'organization_id' => $marca->organization_id,
            'role' => 'operator',
        ]);
    }

    public function test_catalogo_completo_ligado_com_preco_oficial(): void
    {
        $linhas = GenModel::where('provider', 'higgsfield')->get()->keyBy('slug');
        $this->assertGreaterThanOrEqual(24, $linhas->count());
        $this->assertFalse((bool) $linhas['vid-higgsfield-hailuo-23']->is_active, 'Hailuo sai: mais caro que o Wan 3.0');

        foreach ($linhas->where('is_active', true) as $m) {
            $this->assertGreaterThan(0, $m->cost_credits, $m->slug);
            if ($m->kind === 'video') {
                $qs = $m->capabilities['higgsfield']['qualities'];
                $this->assertSame($qs[0]['key'], $m->capabilities['higgsfield']['default_quality'], $m->slug);
                $this->assertSame($qs[0]['p5'], $m->cost_credits, "{$m->slug}: padrão = faixa mais barata");
                $p5 = array_column($qs, 'p5');
                $ordenado = $p5;
                sort($ordenado);
                $this->assertSame($ordenado, $p5, "{$m->slug}: faixas da mais barata para a mais cara");
            }
        }
        // 200 créditos por US$ (docs/custos-e-planos.md): Seedance 2.5 720p = US$0,2647/s.
        $sd = collect($linhas['vid-higgsfield-seedance-25']->capabilities['higgsfield']['qualities'])->keyBy('key');
        $this->assertSame(265, $sd['720p']['p5']);
        $this->assertSame(118, $sd['480p']['p5']);

        // HappyWan: US$0,05/s em 480p = 50 créditos por 5 s.
        $hw = collect($linhas['vid-higgsfield-happywan']->capabilities['higgsfield']['qualities'])->keyBy('key');
        $this->assertSame(50, $hw['480p']['p5']);
        $this->assertSame(400, $hw['1080p']['p10']);
    }

    public function test_caminhos_do_catalogo_existem_na_tabela_do_engine(): void
    {
        // O provider_model_id é a FAMÍLIA da tabela curada do engine (models.go). Divergir aqui
        // vira "modelo não suportado" só em produção — então o PHP confere o arquivo do Go.
        $go = file_get_contents(base_path('../engine/internal/provider/higgsfield/models.go'));
        foreach (GenModel::where('provider', 'higgsfield')->get() as $m) {
            $familia = explode('@', (string) $m->provider_model_id)[0];
            $this->assertStringContainsString('"'.$familia.'"', $go, $m->slug);
        }
    }

    public function test_referencias_seguem_o_schema_de_cada_modelo(): void
    {
        $this->assertSame(0, GenModel::where('slug', 'img-higgsfield-soul-2')->firstOrFail()->refsMax());
        $this->assertSame(3, GenModel::where('slug', 'img-higgsfield-qwen-3')->firstOrFail()->refsMax());
        foreach (['vid-higgsfield-seedance-25', 'vid-higgsfield-kling-3-pro', 'vid-higgsfield-hailuo-23'] as $slug) {
            $this->assertSame(1, GenModel::where('slug', $slug)->firstOrFail()->refsMax(), $slug);
        }
    }

    public function test_nome_do_cliente_nao_cita_o_provedor(): void
    {
        foreach (GenModel::where('provider', 'higgsfield')->get() as $m) {
            $this->assertStringNotContainsStringIgnoringCase('higgsfield', $m->display_name);
        }
    }

    public function test_resource_mostra_origem_so_para_operador_e_esconde_upstream(): void
    {
        $model = GenModel::where('slug', 'vid-higgsfield-seedance-25')->firstOrFail();
        $req = Request::create('/api/gen-models', 'GET');
        $req->setUserResolver(fn () => $this->operador);

        $res = (new GenModelResource($model))->toArray($req);

        $this->assertSame('API Higgsfield', $res['origem']);
        $this->assertSame('bytedance/seedance-2.5', $res['real_name']);
        $this->assertSame('nuvem', $res['runs_on']);
        $this->assertArrayNotHasKey('upstream', $res['capabilities'] ?? []);
        $this->assertArrayNotHasKey('higgsfield', $res['capabilities'] ?? []);
    }

    public function test_generation_keys_contem_provedor_higgsfield(): void
    {
        $providers = collect(GenerationKeys::PROVIDERS)->keyBy('key');
        $this->assertTrue($providers->has('higgsfield'));
        $this->assertSame('Higgsfield', $providers['higgsfield']['label']);
        $this->assertTrue($providers['higgsfield']['testable']);
        $this->assertContains('higgsfield', GenerationKeys::GEN_PROVIDERS['image']);
        $this->assertContains('higgsfield', GenerationKeys::GEN_PROVIDERS['video']);
    }

    public function test_gen_payload_propaga_provider_e_familia(): void
    {
        $model = GenModel::where('slug', 'vid-higgsfield-kling-3-pro')->firstOrFail();
        $line = GenPayload::videoGenLine($model);

        $this->assertSame('higgsfield', $line['video']['provider']);
        $this->assertSame('kling-video/v3.0/pro@1080p', $line['video']['primary']);
    }

    public function test_faixa_escolhida_viaja_no_id_do_modelo(): void
    {
        $model = GenModel::where('slug', 'vid-higgsfield-seedance-25')->firstOrFail();
        $this->assertSame('bytedance/seedance-2.5@480p', GenPayload::videoGenLine($model)['video']['primary']);
        $q = GenPayload::quality($model, '1080p');
        $this->assertSame('bytedance/seedance-2.5@1080p', GenPayload::videoGenLine($model, $q)['video']['primary']);
    }
}
