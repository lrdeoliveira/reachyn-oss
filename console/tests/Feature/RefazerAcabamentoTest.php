<?php

namespace Tests\Feature;

use App\Jobs\RefazerAcabamentoJob;
use App\Models\Draft;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Services\UsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * Refazer SÓ o acabamento pendente: sobre o original salvo, sem gerar nem cobrar de novo,
 * com trava contra duplo clique e restrito à marca ativa.
 */
class RefazerAcabamentoTest extends TestCase
{
    use RefreshDatabase;

    private const ORIG = 'https://s3.example.com/public/reachyn/video/orig.mp4';

    private const ACABADO = 'https://s3.example.com/public/reachyn/video/acabado.mp4';

    private Tenant $a;

    private Tenant $b;

    private User $cliente;

    private Draft $d;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.ffmpeg.url' => 'http://ffmpeg.test', 'services.ffmpeg.token' => 'tok']);
        $this->a = Tenant::factory()->create();
        $this->b = Tenant::factory()->create(['organization_id' => $this->a->organization_id]);
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create(['tenant_id' => $this->a->id, 'organization_id' => $this->a->organization_id, 'role' => 'client']);
        $this->d = Draft::withoutGlobalScopes()->create(['tenant_id' => $this->a->id, 'keyword' => 'x', 'media' => [[
            'id' => 'm1', 'kind' => 'video', 'url' => self::ORIG, 'original' => self::ORIG, 'op' => 'op1',
            'pendente' => ['acabamento'], 'aviso' => 'O acabamento (acabamento) não terminou; a mídia original foi mantida.',
            'acabar_titulos' => ['itens' => []],
        ]]]);
    }

    private function pedir(string $id = 'm1', ?int $draft = null)
    {
        return $this->flushHeaders()->actingAs($this->cliente)
            ->postJson('/api/media/refazer-acabamento', ['draft_id' => $draft ?? $this->d->id, 'id' => $id]);
    }

    public function test_enfileira_so_o_acabamento_e_nao_cobra(): void
    {
        Queue::fake();
        $usage = Mockery::mock(UsageService::class);
        $usage->shouldNotReceive('tryConsume');
        $usage->shouldNotReceive('refund');
        $this->app->instance(UsageService::class, $usage);

        $this->pedir()->assertStatus(202)->assertJson(['ok' => true, 'andamento' => true]);

        Queue::assertPushed(RefazerAcabamentoJob::class, 1);
        $this->flushHeaders()->actingAs($this->cliente)->getJson('/api/media/list')
            ->assertOk()->assertJsonPath('items.0.refazendo', true);
    }

    public function test_duplo_clique_devolve_409_e_nao_enfileira_de_novo(): void
    {
        Queue::fake();
        $this->pedir()->assertStatus(202);
        $this->pedir()->assertStatus(409)->assertJson(['andamento' => true]);
        Queue::assertPushed(RefazerAcabamentoJob::class, 1);
    }

    public function test_marca_errada_e_item_inexistente_dao_404(): void
    {
        Queue::fake();
        $outra = Draft::withoutGlobalScopes()->create(['tenant_id' => $this->b->id, 'keyword' => 'y', 'media' => [['id' => 'm9', 'url' => self::ORIG, 'pendente' => ['audio']]]]);
        $this->pedir('m9', $outra->id)->assertNotFound(); // marca B, usuário está na A
        $this->pedir('nao-existe')->assertNotFound();
        Queue::assertNothingPushed();
    }

    public function test_item_sem_pendencia_da_422(): void
    {
        Queue::fake();
        Draft::mudar($this->d->id, fn ($x) => ['media' => [['id' => 'm1', 'url' => self::ORIG]]]);
        $this->pedir()->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_job_refaz_so_o_que_faltou_sem_chamar_o_motor_nem_debitar(): void
    {
        Http::fake([
            'ffmpeg.test/finish-clip' => Http::response(['url' => self::ACABADO]),
            '*' => Http::response([], 200),
        ]);
        $usage = Mockery::mock(UsageService::class);
        $usage->shouldNotReceive('tryConsume');
        $usage->shouldNotReceive('refund');
        $this->app->instance(UsageService::class, $usage);

        $this->pedir()->assertStatus(202); // fila sync nos testes: já roda

        $m = $this->d->fresh()->media[0];
        $this->assertSame(self::ACABADO, $m['url']);
        $this->assertArrayNotHasKey('pendente', $m);
        $this->assertArrayNotHasKey('original', $m);
        $this->assertFalse(RefazerAcabamentoJob::emAndamento($this->d->id, 'm1'), 'trava solta no fim');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/trim-audio')); // etapa que não faltava
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/v1/'));
    }

    public function test_falha_no_acabamento_mantem_o_original_e_libera_nova_tentativa(): void
    {
        Http::fake(['ffmpeg.test/finish-clip' => Http::response(['error' => 'x'], 500), '*' => Http::response([], 200)]);

        $this->pedir()->assertStatus(202);

        $m = $this->d->fresh()->media[0];
        $this->assertSame(self::ORIG, $m['url']);
        $this->assertSame(['acabamento'], $m['pendente']);
        $this->assertStringContainsString('de novo', $m['aviso']);
        $this->assertFalse(RefazerAcabamentoJob::emAndamento($this->d->id, 'm1'));
    }
}
