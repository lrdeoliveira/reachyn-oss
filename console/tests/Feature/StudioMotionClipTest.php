<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoJob;
use App\Models\Draft;
use App\Models\GenModel;
use App\Models\Organization;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use App\Support\MotionPrompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * POST /api/studio/motion-clip — 🎞️ MOTION: anima a TELA ESTÁTICA aprovada.
 *
 * Trava quatro coisas: (1) a `imageUrl` da tela vem do CLIENTE, então URL de fora do nosso
 * storage é barrada (anti-SSRF) antes de virar referência do clipe; (2) estrutura e técnica são
 * allowlist FECHADA — viram texto no prompt, então lixo cai no default e nunca vaza; (3) o
 * prompt é montado no SERVIDOR (as duas regras fixas têm de estar lá, senão o modelo redesenha
 * os elementos e a identidade da peça se perde); (4) o caminho feliz enfileira o i2v com a tela
 * como `imageUrl` — é isso que diferencia "animar a peça" de "animar do nada".
 */
class StudioMotionClipTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $cliente;

    private const TELA = 'https://s3.example.com/public/reachyn/image/tela.jpg';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(); // a tela é lida para conferir a proporção: nada de rede de verdade no teste
        $this->marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $this->cliente = User::factory()->create([
            'tenant_id' => $this->marca->id,
            'organization_id' => $this->marca->organization_id,
            'role' => 'client',
        ]);
        // provider REAL do catálogo pós-saída do agregador (2026-08-03). Enquanto este fixture
        // dizia 'kie', o teste passava com um mundo que não existe mais: em prod nenhum modelo de
        // vídeo é 'kie', e a guarda do motionClip recusava TODO clique no card Motion. Fixture que
        // descreve catálogo morto é teste que protege o bug.
        GenModel::create([
            'slug' => 'vid-motion', 'kind' => 'video', 'provider' => 'cli-bridge',
            'provider_model_id' => 'mmx-hailuo', 'display_name' => 'Motion', 'is_active' => true,
            'cost_credits' => 5,
        ]);
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'imageUrl' => self::TELA, 'structure' => 'camadas', 'style' => 'colagem',
            'seconds' => 10, 'aspect' => '16:9', 'model' => 'vid-motion',
            'description' => 'como um pedido chega até a sua porta',
        ], $extra);
    }

    public function test_sem_auth_e_401(): void
    {
        $this->postJson('/api/studio/motion-clip', $this->payload())->assertStatus(401);
    }

    public function test_url_de_fora_do_nosso_storage_e_422(): void
    {
        Queue::fake();
        $this->actingAs($this->cliente)
            ->postJson('/api/studio/motion-clip', $this->payload(['imageUrl' => 'https://evil.example.com/x.jpg']))
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_cartelas_sem_frase_e_422(): void
    {
        Queue::fake();
        $this->actingAs($this->cliente)
            ->postJson('/api/studio/motion-clip', $this->payload(['structure' => 'cartelas', 'lines' => []]))
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_sem_modelo_de_video_do_plano_e_422(): void
    {
        Queue::fake();
        $this->actingAs($this->cliente)
            ->postJson('/api/studio/motion-clip', $this->payload(['model' => 'nao-existe']))
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_caminho_feliz_enfileira_o_i2v_com_a_tela_aprovada(): void
    {
        Queue::fake();
        $d = Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'motion']);

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/motion-clip', $this->payload(['draftId' => $d->id]))
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('seconds', 10);

        Queue::assertPushed(GenerateVideoJob::class, function ($job) {
            $p = (array) $this->jobPayload($job);
            $prompt = (string) ($p['prompt'] ?? '');

            return ($p['imageUrl'] ?? null) === self::TELA
                && ($p['narration'] ?? true) === false
                && ($p['duration'] ?? null) === '10'
                && ($p['aspect'] ?? null) === '16:9'
                && str_contains($prompt, MotionPrompt::REGRA_ELEMENTOS)
                && str_contains($prompt, 'no voiceover')
                && str_contains($prompt, 'STYLE LOCK');
        });
    }

    public function test_estrutura_e_tecnica_fora_da_allowlist_caem_no_default(): void
    {
        // Não é 422 de propósito: são campos de VOCABULÁRIO, não de intenção do usuário — o
        // default é uma peça válida. O que não pode é o texto do cliente virar prompt.
        $this->assertSame('camadas', MotionPrompt::estrutura('<script>alert(1)</script>'));
        $this->assertSame('colagem', MotionPrompt::tecnica('qualquer-coisa'));
        $this->assertSame(MotionPrompt::DUR_MAX, MotionPrompt::duracao(999));
        $this->assertSame(MotionPrompt::DUR_MIN, MotionPrompt::duracao(1));
        $this->assertCount(MotionPrompt::MAX_FRASES, MotionPrompt::frases(array_fill(0, 20, 'a')));
    }

    /** O payload do job é privado: lê via reflexão (mesma leitura que o worker faria). */
    /** Regressão de 2026-12-11: o prompt mandava animar uma "cena 2" e terminar em quadro vazio. */
    public function test_camadas_e_uma_cena_so_e_termina_no_proprio_quadro(): void
    {
        $prompt = MotionPrompt::build('uma jornada', 'camadas', 10, [], 'colagem');

        $this->assertStringNotContainsString('SCENE 2', $prompt);
        $this->assertStringNotContainsString('empty', $prompt);
        $this->assertStringContainsString('matching the attached still exactly', $prompt);
        $this->assertStringContainsString('flat cut-paper collage only', $prompt);
    }

    /** Imagem trazida (foto, slide): ganha vida no lugar, sem trava de técnica e sem mexer no texto. */
    public function test_imagem_trazida_nao_leva_a_trava_da_tecnica(): void
    {
        Queue::fake();
        $this->actingAs($this->cliente)
            ->postJson('/api/studio/motion-clip', $this->payload(['ownImage' => true]))
            ->assertOk();

        Queue::assertPushed(GenerateVideoJob::class, function ($job) {
            $prompt = (string) (((array) $this->jobPayload($job))['prompt'] ?? '');

            return ! str_contains($prompt, 'collage only')
                && str_contains($prompt, 'comes alive in place')
                && str_contains($prompt, 'stays perfectly static, sharp and unchanged')
                && str_contains($prompt, MotionPrompt::REGRA_ELEMENTOS);
        });
    }

    /** Slide 4:5 num clipe 9:16: a tela entra inteira no formato do clipe, não na proporção dela. */
    public function test_tela_fora_do_formato_e_ajustada_antes_de_animar(): void
    {
        Queue::fake();
        Storage::fake('media');
        $img = imagecreatetruecolor(1080, 1350);
        ob_start();
        imagejpeg($img);
        $jpg = (string) ob_get_clean();
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([self::TELA => Http::response($jpg, 200, ['Content-Type' => 'image/jpeg'])]);

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/motion-clip', $this->payload(['aspect' => '9:16']))
            ->assertOk();

        Queue::assertPushed(GenerateVideoJob::class, function ($job) {
            $url = (string) (((array) $this->jobPayload($job))['imageUrl'] ?? '');
            if ($url === '' || $url === self::TELA) {
                return false;
            }
            $arquivos = Storage::disk('media')->allFiles();
            $dim = getimagesizefromstring((string) Storage::disk('media')->get($arquivos[0]));

            return count($arquivos) === 1 && $dim[0] === 1080 && $dim[1] === 1920;
        });
    }

    /** Regressão de 2026-12-11: o serviço responde `video_url`; lendo `url` toda junção dava 502. */
    public function test_juntar_le_o_video_do_servico_e_grava_na_galeria(): void
    {
        config(['services.ffmpeg.url' => 'http://ffmpeg.test', 'services.ffmpeg.token' => 't']);
        Http::swap(new \Illuminate\Http\Client\Factory);
        $final = 'https://s3.example.com/public/reachyn/videos/concat_1.mp4';
        Http::fake(['ffmpeg.test/concat-clips' => Http::response(['video_url' => $final, 'filename' => 'concat_1.mp4'])]);
        $d = Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'motion']);
        $a = 'https://s3.example.com/public/reachyn/videos/a.mp4';
        $b = 'https://s3.example.com/public/reachyn/videos/b.mp4';

        $this->actingAs($this->cliente)
            ->postJson('/api/studio/motion-join', ['draftId' => $d->id, 'clipUrls' => [$a, $b], 'aspect' => '9:16'])
            ->assertOk()
            ->assertJsonPath('url', $final)
            ->assertJsonPath('clipes', 2);

        $midia = $d->fresh()->media;
        $this->assertSame($final, $midia[0]['url']);
        $this->assertSame('motion', $midia[0]['style']);
    }

    public function test_texto_na_tela_vai_por_codigo_e_a_ia_nao_escreve(): void
    {
        Queue::fake();
        $this->actingAs($this->cliente)
            ->postJson('/api/studio/motion-clip', $this->payload([
                'titulos' => ['linhas' => ['Do clique à sua porta', 'em 24 horas', 'terceira some'], 'posicao' => 'meio'],
            ]))
            ->assertOk();

        Queue::assertPushed(GenerateVideoJob::class, function ($job) {
            $p = $this->jobPayload($job);
            $t = $p['_acabar']['titulos'] ?? null;

            return str_contains((string) $p['prompt'], 'Do NOT draw, add or animate any text')
                && is_array($t) && count($t['itens']) === 2
                && $t['itens'][0]['texto'] === 'Do clique à sua porta' && $t['itens'][0]['papel'] === 'titulo'
                && $t['itens'][1]['papel'] === 'apoio' && $t['posicao'] === 'meio';
        });
    }

    public function test_sem_texto_o_clipe_ainda_passa_pelo_acabamento_de_volume(): void
    {
        Queue::fake();
        $this->actingAs($this->cliente)->postJson('/api/studio/motion-clip', $this->payload())->assertOk();

        Queue::assertPushed(GenerateVideoJob::class, function ($job) {
            $p = $this->jobPayload($job);

            return array_key_exists('_acabar', $p) && $p['_acabar']['titulos'] === null
                && ! str_contains((string) $p['prompt'], 'Do NOT draw');
        });
    }

    private function jobPayload(GenerateVideoJob $job): array
    {
        $ref = new \ReflectionClass($job);
        foreach ($ref->getProperties() as $p) {
            $p->setAccessible(true);
            $v = $p->getValue($job);
            if (is_array($v) && isset($v['prompt'])) {
                return $v;
            }
        }

        return [];
    }
}
