<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureSubscribed;
use App\Models\Draft;
use App\Models\Organization;
use App\Models\Profile;
use App\Models\Pronuncia;
use App\Models\Tenant;
use App\Models\User;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 🗣️ PRONÚNCIA E VOZ do canal (live do Antares, 2026-12-10): dicionário por marca/perfil, prévia
 * do texto falado, velocidade por formato e o encaixe na montagem do Short (a voz recebe o falado,
 * a legenda continua com o script).
 */
class PronunciaEVozTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $marca;

    private User $cliente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureSubscribed::class);
        [$this->marca, $this->cliente] = $this->nova();
    }

    /** @return array{0:Tenant,1:User} */
    private function nova(): array
    {
        $marca = Tenant::factory()->for(Organization::factory()->paying('studio', 100000))->create();
        TenantScope::flushActiveTenantCache();
        $u = User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => 'client']);

        return [$marca, $u];
    }

    public function test_sem_login_e_401(): void
    {
        $this->getJson('/api/pronuncias')->assertStatus(401);
    }

    public function test_crud_do_dicionario_da_marca_e_do_perfil(): void
    {
        $perfil = Profile::create(['tenant_id' => $this->marca->id, 'name' => 'Canal', 'is_default' => true]);
        $api = $this->actingAs($this->cliente);

        $id = $api->postJson('/api/pronuncias', ['palavra' => 'Acme', 'fala' => 'Ácmi'])->assertCreated()->json('pronuncia.id');
        $api->postJson('/api/pronuncias', ['palavra' => 'IA', 'fala' => 'i a', 'profileId' => $perfil->id])->assertCreated();
        // Repetida no mesmo escopo (sem diferenciar maiúscula) é recusada.
        $api->postJson('/api/pronuncias', ['palavra' => 'acme', 'fala' => 'x'])->assertStatus(422);
        // Artigo/preposição nunca entra.
        $api->postJson('/api/pronuncias', ['palavra' => 'para', 'fala' => 'pára'])->assertStatus(422)->assertJsonPath('ok', false);

        $api->patchJson("/api/pronuncias/{$id}", ['fala' => 'Ácmii'])->assertOk()->assertJsonPath('pronuncia.fala', 'Ácmii');
        $lista = $api->getJson('/api/pronuncias')->assertOk();
        $this->assertCount(2, $lista->json('pronuncias'));
        $this->assertSame(1.15, $lista->json('velocidadePadrao.curto'));
        $this->assertSame($perfil->id, $lista->json('perfis.0.id'));

        $api->deleteJson("/api/pronuncias/{$id}")->assertOk();
        $this->assertSame(1, Pronuncia::count());
    }

    public function test_marca_nao_ve_nem_altera_o_dicionario_de_outra(): void
    {
        [$outra, $outroCliente] = $this->nova();
        $alheia = Pronuncia::create(['tenant_id' => $outra->id, 'palavra' => 'Segredo', 'fala' => 'segrêdo']);
        $perfilAlheio = Profile::create(['tenant_id' => $outra->id, 'name' => 'Deles']);
        TenantScope::flushActiveTenantCache();

        $api = $this->actingAs($this->cliente);
        $this->assertSame([], $api->getJson('/api/pronuncias')->json('pronuncias'));
        $api->patchJson("/api/pronuncias/{$alheia->id}", ['fala' => 'x'])->assertNotFound();
        $api->deleteJson("/api/pronuncias/{$alheia->id}")->assertNotFound();
        $api->postJson('/api/pronuncias', ['palavra' => 'X', 'fala' => 'xis', 'profileId' => $perfilAlheio->id])->assertNotFound();
        $api->patchJson("/api/pronuncias/perfis/{$perfilAlheio->id}/velocidade", ['curto' => 1.1])->assertNotFound();
        $this->assertSame('segrêdo', $alheia->fresh()->fala);
    }

    public function test_previa_mostra_o_falado_e_os_avisos_e_o_perfil_vence_a_marca(): void
    {
        Profile::create(['tenant_id' => $this->marca->id, 'name' => 'Principal', 'is_default' => true]);
        $perfil = Profile::create(['tenant_id' => $this->marca->id, 'name' => 'Canal']);
        Pronuncia::create(['tenant_id' => $this->marca->id, 'palavra' => 'IA', 'fala' => 'inteligência artificial']);
        Pronuncia::create(['tenant_id' => $this->marca->id, 'profile_id' => $perfil->id, 'palavra' => 'IA', 'fala' => 'i a']);

        $api = $this->actingAs($this->cliente);
        $marca = $api->postJson('/api/pronuncias/previa', ['texto' => 'A IA custa R$ 50 por mês no IBGE.'])->assertOk();
        $this->assertSame('A inteligência artificial custa cinquenta reais por mês no IBGE.', $marca->json('falado'));
        $this->assertContains('sigla', array_column($marca->json('avisos'), 'tipo'));

        $doPerfil = $api->postJson('/api/pronuncias/previa', ['texto' => 'A IA custa R$ 50 por mês.', 'profileId' => $perfil->id])->assertOk();
        $this->assertSame('A i a custa cinquenta reais por mês.', $doPerfil->json('falado'));

        $curta = $api->postJson('/api/pronuncias/previa', ['texto' => 'Oi.'])->assertOk();
        $this->assertSame('curta', $curta->json('avisos.0.tipo'));
    }

    public function test_velocidade_por_perfil_fica_no_limite_e_volta_ao_padrao(): void
    {
        $perfil = Profile::create(['tenant_id' => $this->marca->id, 'name' => 'Canal']);
        $api = $this->actingAs($this->cliente);
        $api->patchJson("/api/pronuncias/perfis/{$perfil->id}/velocidade", ['curto' => 1.5, 'longo' => 0.95])
            ->assertOk()->assertJsonPath('curto', 1.2)->assertJsonPath('longo', 0.95);
        $api->patchJson("/api/pronuncias/perfis/{$perfil->id}/velocidade", ['curto' => null])
            ->assertOk()->assertJsonPath('curto', 1.15)->assertJsonPath('longo', 0.95);
    }

    public function test_short_manda_o_falado_para_a_voz_e_o_script_para_a_legenda(): void
    {
        $perfil = Profile::create(['tenant_id' => $this->marca->id, 'name' => 'Canal', 'is_default' => true, 'narracao_vel_curto' => 1.1]);
        Pronuncia::create(['tenant_id' => $this->marca->id, 'palavra' => 'Acme', 'fala' => 'Ácmi']);
        $img = 'https://s3.example.com/reachyn/a.png';
        $d = Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'teste', 'story' => ['lang' => 'pt-BR', 'scenes' => [
            ['image_url' => $img, 'voiceover' => 'O Acme custa R$ 50 por mês para a sua marca.'],
            ['image_url' => $img, 'voiceover' => 'O mar é salgado por causa dos rios que correm.'],
        ]]]);
        Http::fake(['*/v1/storyvideo' => Http::response(['url' => 'https://s3.example.com/reachyn/s.mp4'])]);

        $res = $this->actingAs($this->cliente)->postJson('/api/studio/story-video', ['draftId' => $d->id, 'music' => false])->assertOk();
        $this->assertSame([], $res->json('avisosVoz'));

        Http::assertSent(function (HttpRequest $req) {
            if (! str_ends_with($req->url(), '/v1/storyvideo')) {
                return false;
            }
            $b = $req->data();
            $this->assertSame(1.1, $b['ttsSpeed']);
            $this->assertSame('O Acme custa R$ 50 por mês para a sua marca.', $b['beats'][0]['script']);
            $this->assertSame('O Ácmi custa cinquenta reais por mês para a sua marca.', $b['beats'][0]['say']);
            $this->assertContains(['R$ 50', 'cinquenta reais'], $b['beats'][0]['say_map']);
            $this->assertArrayNotHasKey('say', $b['beats'][1]);

            return true;
        });
    }

    public function test_short_horizontal_usa_a_velocidade_do_longo(): void
    {
        $img = 'https://s3.example.com/reachyn/a.png';
        $d = Draft::create(['tenant_id' => $this->marca->id, 'keyword' => 'teste', 'story' => ['lang' => 'pt-BR', 'scenes' => [
            ['image_url' => $img, 'voiceover' => 'O mar é salgado por causa dos rios que correm.'],
        ]]]);
        Http::fake(['*/v1/storyvideo' => Http::response(['url' => 'https://s3.example.com/reachyn/s.mp4'])]);
        $this->actingAs($this->cliente)->postJson('/api/studio/story-video', ['draftId' => $d->id, 'aspect' => '16:9', 'music' => false])->assertOk();
        Http::assertSent(fn (HttpRequest $req) => str_ends_with($req->url(), '/v1/storyvideo') && $req->data()['ttsSpeed'] === 1.0);
    }

    public function test_narracao_avulsa_fala_o_texto_falado_e_devolve_tempos_com_a_grafia_original(): void
    {
        Http::fake(['*/v1/tts' => Http::response(['url' => 'https://s3.example.com/reachyn/n.mp3', 'duration' => 1.9, 'words' => [
            ['word' => 'Custa', 'start' => 0.0, 'end' => 0.4],
            ['word' => 'cinquenta', 'start' => 0.5, 'end' => 1.0],
            ['word' => 'reais', 'start' => 1.0, 'end' => 1.4],
            ['word' => 'hoje.', 'start' => 1.5, 'end' => 1.9],
        ]])]);
        $res = $this->actingAs($this->cliente)->postJson('/api/studio/tts', ['text' => 'Custa R$ 50 hoje.', 'timestamps' => true])->assertOk();
        $this->assertSame('Custa cinquenta reais hoje.', $res->json('falado'));
        $this->assertSame(['Custa', 'R$', '50', 'hoje.'], array_column($res->json('words'), 'word'));
        Http::assertSent(fn (HttpRequest $req) => str_ends_with($req->url(), '/v1/tts') && $req->data()['text'] === 'Custa cinquenta reais hoje.');
    }
}
