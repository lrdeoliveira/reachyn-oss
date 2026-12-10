<?php

namespace Tests\Feature;

use App\Jobs\AnimationSceneJob;
use App\Models\AnimationProject;
use App\Models\Organization;
use App\Models\Tenant;
use App\Services\AnimationFlow;
use App\Services\UsageService;
use Database\Factories\AnimationProjectFactory as Scene;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 🎥 Transição do plano-sequência: quando o clipe vai de um keyframe ao próximo, a câmera é
 * escrita pelo engine a partir dos dois quadros (/v1/transition) e entra no lugar da câmera do
 * roteiro. O que estes testes travam: o texto chega ao /v1/filmclip, as peças internas não vazam
 * para o engine, e a falha da leitura não derruba a cena.
 */
class AnimationTransicaoTest extends TestCase
{
    use RefreshDatabase;

    private const KF = 'https://example.com/public/reachyn/image/kf1.jpg';

    private const KF_FIM = 'https://example.com/public/reachyn/image/kf2.jpg';

    private const CLIPE = 'https://example.com/public/reachyn/video/ok.mp4';

    /** @param  array<string,mixed>  $extra */
    private function rodar(AnimationProject $p, Tenant $t, array $extra): void
    {
        (new AnimationSceneJob($p->id, $t->id, 0, null, array_merge([
            'prompt' => 'ACAO. camera do roteiro. TRAVA',
            'imageUrl' => self::KF,
            'duration' => '5', 'aspect' => '9:16',
            'gen_lines' => ['video' => ['primary' => 'm', 'provider' => 'kie']],
        ], $extra), 1, 10))->handle(app(UsageService::class));
    }

    private function projeto(Tenant $t): AnimationProject
    {
        return AnimationProject::factory()->animating([Scene::scenePendente(1), Scene::scenePendente(2)])->create(['tenant_id' => $t->id]);
    }

    private function tenant(): Tenant
    {
        return Tenant::factory()->for(Organization::factory()->paying('studio', 10000))->create();
    }

    /** @return array<string,mixed> */
    private function corpoDoClipe(): array
    {
        $req = collect(Http::recorded())->map(fn ($par) => $par[0])
            ->first(fn (Request $r) => str_ends_with($r->url(), '/v1/filmclip'));
        $this->assertNotNull($req, 'o clipe precisa ter sido pedido');

        return $req->data();
    }

    public function test_camera_lida_dos_quadros_entra_no_prompt_do_clipe(): void
    {
        $t = $this->tenant();
        Http::fake([
            '*/v1/transition' => Http::response(['prompt' => 'The camera orbits left past the lamp.']),
            '*/v1/filmclip' => Http::response(['url' => self::CLIPE]),
        ]);
        $p = $this->projeto($t);

        $this->rodar($p, $t, [
            'endImageUrl' => self::KF_FIM,
            'transicao' => ['acao' => 'ACAO.', 'trava' => ' TRAVA', 'contexto' => 'ela abre a porta'],
        ]);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/transition')
            && $r['imageUrl'] === self::KF && $r['endImageUrl'] === self::KF_FIM && $r['hint'] === 'ela abre a porta');
        $corpo = $this->corpoDoClipe();
        $this->assertSame('ACAO. The camera orbits left past the lamp. TRAVA', $corpo['prompt']);
        $this->assertArrayNotHasKey('transicao', $corpo, 'peça interna do console não vai para o engine');
        $this->assertSame(self::KF_FIM, $corpo['endImageUrl']);

        $sc = array_values((array) $p->fresh()->storyboard)[0];
        $this->assertSame('The camera orbits left past the lamp.', $sc['transition_prompt']);
        $this->assertSame('ready', $sc['video_status']);
    }

    public function test_leitura_falhando_mantem_a_camera_do_roteiro(): void
    {
        $t = $this->tenant();
        Http::fake([
            '*/v1/transition' => Http::response(['error' => 'x'], 502),
            '*/v1/filmclip' => Http::response(['url' => self::CLIPE]),
        ]);
        $p = $this->projeto($t);

        $this->rodar($p, $t, [
            'endImageUrl' => self::KF_FIM,
            'transicao' => ['acao' => 'ACAO.', 'trava' => ' TRAVA', 'contexto' => ''],
        ]);

        $corpo = $this->corpoDoClipe();
        $this->assertSame('ACAO. camera do roteiro. TRAVA', $corpo['prompt']);
        $this->assertArrayNotHasKey('transicao', $corpo);
        $this->assertSame('ready', array_values((array) $p->fresh()->storyboard)[0]['video_status']);
    }

    public function test_clipe_sem_quadro_final_nao_pede_transicao(): void
    {
        $t = $this->tenant();
        Http::fake(['*/v1/filmclip' => Http::response(['url' => self::CLIPE])]);
        $p = $this->projeto($t);

        $this->rodar($p, $t, []);

        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/v1/transition'));
        $this->assertSame('ACAO. camera do roteiro. TRAVA', $this->corpoDoClipe()['prompt']);
    }

    public function test_prompt_do_clipe_monta_acao_camera_e_trava_nessa_ordem(): void
    {
        $this->assertSame('A. cam T', AnimationFlow::promptDoClipe('A.', ' cam ', ' T'));
        $this->assertSame('A. T', AnimationFlow::promptDoClipe('A.', '', ' T'));
    }
}
