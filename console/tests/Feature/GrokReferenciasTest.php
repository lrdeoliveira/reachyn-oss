<?php

namespace Tests\Feature;

use App\Jobs\GenerateCenaQuadroJob;
use App\Jobs\GenerateCharacterJob;
use App\Jobs\GenerateVoxSceneJob;
use App\Models\Character;
use App\Models\ElencoPronto;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * As três ideias do 2026-12-12, todas pelo Grok da assinatura:
 *  1. clipe direto do personagem, sem gerar o quadro (referências no lugar do quadro inicial);
 *  2. imagem-base a partir de 2 a 4 fotos;
 *  3. elenco pronto copiado para a conta sem gastar crédito.
 */
class GrokReferenciasTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = 'https://s3.exemplo.test/public';

    private User $cliente;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.media.url' => self::BASE, 'services.engine.url' => 'http://engine.test', 'services.engine.admin_token' => 'x']);
        $org = Organization::factory()->paying('studio', 100000)->create();
        $this->tenant = Tenant::factory()->create(['organization_id' => $org->id]);
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $this->tenant->id, 'organization_id' => $org->id, 'role' => 'client']);
        foreach ([
            ['vid-grok', 'video', 'grok', ['refs' => true, 'refs_max' => 6, 'ref_video' => true, 'last_frame' => true]],
            ['vid-sem-ref', 'video', 'outro', []],
            ['img-grok', 'image', 'grok', ['refs' => true, 'refs_max' => 4]],
            ['img-teste', 'image', 'teste-img', ['refs' => true, 'refs_max' => 3]],
        ] as [$slug, $kind, $mid, $caps]) {
            GenModel::updateOrCreate(['slug' => $slug], [
                'display_name' => $slug, 'kind' => $kind, 'provider' => 'cli-bridge', 'provider_model_id' => $mid,
                'subtype' => $kind === 'video' ? 'image_to_video' : 'text_to_image',
                'cost_credits' => 10, 'is_active' => true, 'min_plan' => null, 'capabilities' => $caps,
            ]);
        }
        Queue::fake();
    }

    private function ana(): Character
    {
        return Character::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Ana', 'base_url' => self::BASE.'/ana.png',
            'lock' => 'woman with a yellow raincoat',
            'views' => ['front' => self::BASE.'/ana-frente.png', 'back' => self::BASE.'/ana-costas.png'],
        ]);
    }

    private function storyboard(string $video, bool $semQuadro, string $imagePrompt = 'Ana walks away, seen from behind, along a rainy street'): int
    {
        $c = $this->ana();

        return (int) $this->actingAs($this->cliente)->postJson('/api/studio/vox-storyboard', [
            'tema' => 'Tema', 'aspect' => '9:16', 'duration' => '5', 'style' => 'cinematografico',
            'model' => $video, 'image_model' => 'img-teste', 'char_ids' => [$c->id], 'sem_quadro' => $semQuadro,
            'beats' => [['caption' => 'a', 'script' => 'Ela vai embora.', 'image_prompt' => $imagePrompt, 'sfx' => '']],
        ])->assertOk()->json('draftId');
    }

    public function test_sem_quadro_no_grok_anima_direto_das_referencias(): void
    {
        $draft = $this->storyboard('vid-grok', true);

        $this->actingAs($this->cliente)->postJson('/api/studio/vox-cena', ['draftId' => $draft, 'index' => 0])->assertOk();

        Queue::assertPushed(GenerateVoxSceneJob::class, fn ($j) => $j->endpoint === '/v1/video'
            && ($j->payload['refMode'] ?? '') === 'reference'
            && $j->payload['imageUrls'] === [self::BASE.'/ana.png', self::BASE.'/ana-costas.png']
            && ! isset($j->payload['imageUrl'])
            && str_contains($j->payload['prompt'], 'yellow raincoat'));
    }

    public function test_sem_quadro_no_lote_nao_gera_quadro(): void
    {
        $draft = $this->storyboard('vid-grok', true);

        $this->actingAs($this->cliente)->postJson('/api/studio/cena-gerar-tudo', ['draftId' => $draft])->assertOk();

        Queue::assertPushed(GenerateVoxSceneJob::class, fn ($j) => ($j->payload['refMode'] ?? '') === 'reference');
        Queue::assertNotPushed(GenerateCenaQuadroJob::class);
    }

    public function test_motor_sem_ref_video_continua_exigindo_o_quadro(): void
    {
        $draft = $this->storyboard('vid-sem-ref', true);

        $this->actingAs($this->cliente)->postJson('/api/studio/vox-cena', ['draftId' => $draft, 'index' => 0])
            ->assertStatus(422)->assertJsonPath('etapa', 'quadro');
        Queue::assertNotPushed(GenerateVoxSceneJob::class);
    }

    public function test_sem_a_opcao_o_grok_segue_pelo_quadro(): void
    {
        $draft = $this->storyboard('vid-grok', false);

        $this->actingAs($this->cliente)->postJson('/api/studio/vox-cena', ['draftId' => $draft, 'index' => 0])
            ->assertStatus(422)->assertJsonPath('etapa', 'quadro');
    }

    public function test_base_de_varias_fotos_vai_pro_grok_com_todas(): void
    {
        Storage::fake('media');
        $c = Character::create(['tenant_id' => $this->tenant->id, 'name' => 'Eu', 'description' => 'o dono da marca']);

        $r = $this->actingAs($this->cliente)->post("/api/characters/{$c->id}/base-from-photos", [
            'files' => [UploadedFile::fake()->image('rosto.jpg'), UploadedFile::fake()->image('corpo.jpg'), UploadedFile::fake()->image('lado.jpg')],
        ], ['Accept' => 'application/json'])->assertOk();

        $this->assertCount(3, $r->json('photos'));
        Queue::assertPushed(GenerateCharacterJob::class, fn ($j) => $j->task === 'base'
            && count($j->imagePayload['imageUrls']) === 3
            && $j->imagePayload['model'] === 'grok'
            && str_contains($j->imagePayload['prompt'], 'SAME single subject'));
    }

    public function test_base_de_fotos_exige_ao_menos_duas(): void
    {
        $c = Character::create(['tenant_id' => $this->tenant->id, 'name' => 'Eu']);

        $this->actingAs($this->cliente)->post("/api/characters/{$c->id}/base-from-photos", [
            'files' => [UploadedFile::fake()->image('rosto.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(422);
        Queue::assertNotPushed(GenerateCharacterJob::class);
    }

    public function test_elenco_pronto_lista_so_os_com_imagem_e_copia_sem_credito(): void
    {
        ElencoPronto::create(['chave' => 'ana-apresentadora', 'nome' => 'Ana', 'papel' => 'Apresentadora', 'descricao' => 'woman', 'estilo' => 'realista', 'base_url' => self::BASE.'/elenco-ana.png']);
        ElencoPronto::create(['chave' => 'sem-imagem', 'nome' => 'X', 'papel' => 'x', 'descricao' => 'x', 'estilo' => 'realista']);

        $this->actingAs($this->cliente)->getJson('/api/characters/elenco')->assertOk()
            ->assertJsonCount(1, 'elenco')->assertJsonPath('elenco.0.chave', 'ana-apresentadora');

        $saldo = $this->tenant->organization->fresh()->credit_balance ?? null;
        $r = $this->actingAs($this->cliente)->postJson('/api/characters/elenco/ana-apresentadora')->assertCreated();
        $this->assertSame(self::BASE.'/elenco-ana.png', $r->json('character.base_url'));
        $this->assertSame($this->tenant->id, (int) $r->json('character.tenant_id'));
        $this->assertSame($saldo, $this->tenant->organization->fresh()->credit_balance ?? null);

        $this->actingAs($this->cliente)->postJson('/api/characters/elenco/sem-imagem')->assertNotFound();
    }
}
