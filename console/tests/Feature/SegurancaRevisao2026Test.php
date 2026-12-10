<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Models\Profile;
use App\Models\Tenant;
use App\Models\User;
use App\Rules\MidiaDaCasa;
use App\Scopes\TenantScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 🔒 Correções da revisão de segurança de 2026-12-10 (endereços buscados pelo servidor e perfil de rede). */
class SegurancaRevisao2026Test extends TestCase
{
    use RefreshDatabase;

    private function usuario(string $papel = 'client'): User
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();

        return User::factory()->create(['tenant_id' => $marca->id, 'organization_id' => $marca->organization_id, 'role' => $papel]);
    }

    public function test_midia_da_casa_so_aceita_o_nosso_armazenamento_e_caminho_interno(): void
    {
        config(['filesystems.disks.media.url' => 'https://example.com/public']);

        foreach (['', 'https://example.com/public/reachyn/a.png', '/api/image/file/abc.png'] as $ok) {
            $this->assertTrue(MidiaDaCasa::aceita($ok), $ok);
        }
        foreach ([
            'http://169.254.169.254/latest/meta-data/', 'http://localhost:8080/v1/admin', 'http://engine:8080/x',
            'javascript:alert(1)', 'file:///etc/passwd', '//evil.test/a.png', '/api/../admin', 'https://example.com.evil.test/a.png',
            'https://evil.test/public/a.png', 'gopher://x',
        ] as $ruim) {
            $this->assertFalse(MidiaDaCasa::aceita($ruim), $ruim);
        }
    }

    public function test_personagem_e_elemento_recusam_endereco_de_fora(): void
    {
        $u = $this->usuario();
        $c = Character::create(['tenant_id' => $u->tenant_id, 'name' => 'Mel']);
        $this->actingAs($u)->patchJson("/api/characters/{$c->id}", ['base_url' => 'http://169.254.169.254/latest/meta-data/'])
            ->assertStatus(422)->assertJsonValidationErrors('base_url');
        $this->assertNull($c->fresh()->base_url);

        $this->actingAs($u)->postJson('/api/elements', ['name' => 'Caneca', 'image_url' => 'javascript:alert(1)'])
            ->assertStatus(422)->assertJsonValidationErrors('image_url');
    }

    public function test_cliente_nao_adota_perfil_de_rede_existente_e_operador_nao_pega_o_de_outra_marca(): void
    {
        Http::fake();
        $dono = $this->usuario();
        Profile::create(['tenant_id' => $dono->tenant_id, 'name' => 'Loja', 'zernio_profile_id' => 'prof_abc123', 'is_default' => true]);

        TenantScope::flushActiveTenantCache();
        $outro = $this->usuario();
        $this->actingAs($outro)->postJson('/api/connections/profile', ['name' => 'Meu', 'zernio_profile_id' => 'prof_abc123'])->assertStatus(403);

        TenantScope::flushActiveTenantCache();
        $op = $this->usuario('operator');
        $this->actingAs($op)->postJson('/api/connections/profile', ['name' => 'Meu', 'zernio_profile_id' => 'prof_abc123'])->assertStatus(409);

        $this->assertSame(1, Profile::withoutGlobalScopes()->where('zernio_profile_id', 'prof_abc123')->count());
    }
}
