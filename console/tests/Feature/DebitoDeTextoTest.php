<?php

namespace Tests\Feature;

use App\Models\CreditTransaction;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 💳 Rotas de texto por IA cobram crédito e têm teto (achado "rotas de texto por IA sem débito",
 * docs/PLANO-REVISAO-2026-12.md). Mesmo mecanismo da imagem e do vídeo: reserva antes, estorna
 * se falhar, 402 sem saldo, e o limite compartilhado `throttle:texto-ia`.
 */
class DebitoDeTextoTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.engine.url' => 'http://engine.test',
            'services.engine.admin_token' => 'x',
            'texto_ia.custos.padrao' => 1,
            'texto_ia.custos.pesquisa' => 1,
            'texto_ia.custos.pesquisa_profunda' => 5,
            'texto_ia.custos.leitura_visual' => 2,
            'texto_ia.limite.por_minuto' => 40,
            'texto_ia.limite.por_hora' => 600,
        ]);
        $this->marca = $this->marcaCom(Organization::factory()->paying('enterprise', 100));
    }

    private function marcaCom($org): Tenant
    {
        $marca = Tenant::factory()->for($org)->create();
        TenantScope::flushActiveTenantCache();
        $this->user = User::factory()->create([
            'tenant_id' => $marca->id,
            'organization_id' => $marca->organization_id,
            'role' => 'client',
        ]);

        return $marca;
    }

    private function saldo(): int
    {
        return (int) $this->marca->organization->fresh()->credit_balance;
    }

    private function rascunhoPesquisado(): Draft
    {
        return Draft::create([
            'tenant_id' => $this->marca->id,
            'keyword' => 'café',
            'research' => ['summary' => 'Resumo sobre café especial.'],
        ]);
    }

    private function modeloDeTexto(string $slug, int $custo): GenModel
    {
        return GenModel::updateOrCreate(['slug' => $slug], [
            'display_name' => $slug, 'kind' => 'text', 'provider' => 'kie',
            'provider_model_id' => $slug.'-real', 'cost_credits' => $custo,
            'is_active' => true, 'is_unstable' => false, 'min_plan' => null,
        ]);
    }

    public function test_debita_o_custo_da_config_quando_a_ia_responde(): void
    {
        config(['texto_ia.custos.padrao' => 3]);
        Http::fake(['engine.test/v1/imageprompt' => Http::response(['prompt' => 'xícara sobre mesa de madeira'])]);
        $d = $this->rascunhoPesquisado();

        $this->actingAs($this->user)->postJson('/api/studio/imageprompt', ['draftId' => $d->id])
            ->assertOk()->assertJsonPath('prompt', 'xícara sobre mesa de madeira');

        $this->assertSame(97, $this->saldo(), 'cobra o valor de texto_ia.custos.padrao');
    }

    public function test_debita_o_preco_do_modelo_escolhido(): void
    {
        $this->modeloDeTexto('txt-teste-caro', 4);
        Http::fake(['engine.test/v1/storystructure' => Http::response(['logline' => 'Uma ideia', 'acts' => []])]);

        $this->actingAs($this->user)->postJson('/api/animation-structure', ['theme' => 'um farol', 'textModel' => 'txt-teste-caro'])
            ->assertOk();

        $this->assertSame(96, $this->saldo(), 'com modelo escolhido vale o cost_credits dele');
    }

    public function test_nao_debita_quando_a_ia_falha(): void
    {
        Http::fake([
            'engine.test/v1/imageprompt' => Http::response(['error' => 'x'], 500),
            'engine.test/v1/deepsearch' => Http::response(['error' => 'x'], 500),
            'engine.test/v1/visualbrief' => Http::response(['brief' => ''], 200),
        ]);
        $d = $this->rascunhoPesquisado();

        $this->actingAs($this->user)->postJson('/api/studio/imageprompt', ['draftId' => $d->id])->assertStatus(502);
        $this->actingAs($this->user)->postJson('/api/studio/deepsearch', ['keyword' => 'café'])->assertStatus(502);
        $this->actingAs($this->user)->postJson('/api/studio/visual-brief', ['refs' => ['https://s3.example.com/reachyn/marca/ref.png']])->assertStatus(502);

        $this->assertSame(100, $this->saldo(), 'falha nossa é estornada');
    }

    public function test_402_com_mensagem_clara_sem_saldo_e_sem_chamar_a_ia(): void
    {
        $this->marca = $this->marcaCom(Organization::factory()->paying('enterprise', 0));
        Http::fake();
        $d = $this->rascunhoPesquisado();

        $r = $this->actingAs($this->user)->postJson('/api/studio/imageprompt', ['draftId' => $d->id])->assertStatus(402);

        $this->assertSame('insufficient_credits', $r->json('code'));
        $this->assertStringContainsString('Créditos insuficientes para gerar texto com IA', (string) $r->json('error'));
        $this->assertSame(1, $r->json('required'));
        $this->assertSame(0, $r->json('balance'));
        Http::assertNothingSent();
    }

    public function test_429_no_limite_compartilhado_entre_as_rotas_de_texto(): void
    {
        config(['texto_ia.limite.por_minuto' => 2]);
        Http::fake([
            'engine.test/v1/imageprompt' => Http::response(['prompt' => 'p']),
            'engine.test/v1/mediaprompts' => Http::response(['imagePrompt' => 'p', 'videoPrompt' => 'v']),
        ]);
        $d = $this->rascunhoPesquisado();

        $this->actingAs($this->user)->postJson('/api/studio/imageprompt', ['draftId' => $d->id])->assertOk();
        $this->actingAs($this->user)->postJson('/api/studio/imageprompt', ['draftId' => $d->id])->assertOk();
        // Outra rota de texto: o limite é o MESMO balde.
        $this->actingAs($this->user)->postJson('/api/studio/mediaprompts', ['draftId' => $d->id])->assertStatus(429);

        $this->assertSame(98, $this->saldo(), 'o pedido barrado no limite não é cobrado');
    }

    public function test_conta_exempt_nao_paga_e_fica_no_extrato(): void
    {
        $this->marca = $this->marcaCom(Organization::factory()); // exempt (operador / uso interno)
        Http::fake(['engine.test/v1/imageprompt' => Http::response(['prompt' => 'p'])]);
        $d = $this->rascunhoPesquisado();

        $this->actingAs($this->user)->postJson('/api/studio/imageprompt', ['draftId' => $d->id])->assertOk();

        $this->assertSame(0, $this->saldo());
        $lanc = CreditTransaction::where('organization_id', $this->marca->organization_id)->sole();
        $this->assertSame(0, (int) $lanc->delta);
        $this->assertSame(-1, (int) data_get($lanc, 'meta.would_be'), 'o extrato guarda o custo que seria cobrado');
    }

    /** A história cobra o roteiro UMA vez no controller; o job que chama /v1/story não cobra de novo. */
    public function test_historia_nao_cobra_o_texto_duas_vezes(): void
    {
        $this->modeloDeTexto('txt-teste-historia', 3);
        Http::fake(['engine.test/v1/story' => Http::response(['title' => 'T', 'scenes' => [['title' => 'c1', 'voiceover' => 'v']]])]);

        $this->actingAs($this->user)->postJson('/api/studio/story', ['theme' => 'um farol', 'textModel' => 'txt-teste-historia'])
            ->assertOk();

        $this->assertSame(97, $this->saldo());
        Http::assertSentCount(1);
    }

    public function test_pesquisa_paga_cobra_a_busca_e_o_resumo_separados(): void
    {
        $this->modeloDeTexto('txt-teste-resumo', 2);
        Http::fake([
            'engine.test/v1/research' => Http::response(['results' => [['title' => 'a', 'url' => 'https://a', 'content' => 'c']], 'answer' => 'r']),
            'engine.test/v1/summarize' => Http::response(['summary' => 's', 'brief' => 'b']),
        ]);

        $this->actingAs($this->user)->postJson('/api/studio/research', ['keyword' => 'café', 'textModel' => 'txt-teste-resumo'])
            ->assertOk()->assertJsonPath('research.summary', 's');

        $this->assertSame(97, $this->saldo(), 'busca (1) + resumo pelo modelo (2), uma vez cada');
    }

    public function test_pesquisa_sem_saldo_para_o_resumo_entrega_a_busca_ja_paga(): void
    {
        $this->marca = $this->marcaCom(Organization::factory()->paying('enterprise', 1));
        $this->modeloDeTexto('txt-teste-resumo', 2);
        Http::fake([
            'engine.test/v1/research' => Http::response(['results' => [['title' => 'a', 'url' => 'https://a', 'content' => 'c']], 'answer' => 'resposta']),
            'engine.test/v1/summarize' => Http::response(['summary' => 's']),
        ]);

        $this->actingAs($this->user)->postJson('/api/studio/research', ['keyword' => 'café', 'textModel' => 'txt-teste-resumo'])
            ->assertOk()->assertJsonPath('research.summary', 'resposta');

        $this->assertSame(0, $this->saldo());
    }

    /** Conta em teste não tem saldo: a busca segue só na cota diária, sem débito nem 402. */
    public function test_pesquisa_no_teste_nao_debita_e_usa_a_cota_diaria(): void
    {
        $this->marca = $this->marcaCom(Organization::factory()->state([
            'plan' => '', 'billing_status' => 'none', 'credit_balance' => 0, 'trial_ends_at' => now()->addDays(3),
        ]));
        Http::fake(['engine.test/v1/research' => Http::response(['results' => [], 'answer' => 'r'])]);

        $this->actingAs($this->user)->postJson('/api/generate/research', ['keyword' => 'café'])->assertOk();
        $this->actingAs($this->user)->postJson('/api/studio/research', ['keyword' => 'café'])->assertOk();

        $this->assertSame(0, $this->saldo());
        $this->assertSame(0, CreditTransaction::where('organization_id', $this->marca->organization_id)->count());
    }

    public function test_custos_de_texto_aparecem_no_uso(): void
    {
        config(['texto_ia.custos.pesquisa_profunda' => 7]);

        $this->actingAs($this->user)->getJson('/api/usage')
            ->assertOk()
            ->assertJsonPath('credits.text_costs.pesquisa_profunda', 7)
            ->assertJsonPath('credits.text_costs.padrao', 1);
    }
}
