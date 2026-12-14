<?php

namespace Tests\Feature;

use App\Models\AnimationProject;
use App\Models\Character;
use App\Models\Organization;
use App\Models\Tenant;
use App\Services\AnimationFlow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Keyframe de costas leva a vista de costas do personagem da biblioteca, sem furar o cap de 4. */
class AnimationVistaDoPersonagemTest extends TestCase
{
    use RefreshDatabase;

    private const M = 'https://s3.example.com/public/reachyn/image/';

    private function projeto(string $imagePrompt, array $nomes = ['Bruxa']): AnimationProject
    {
        $t = Tenant::factory()->for(Organization::factory()->paying('studio', 10000))->create();
        $c = Character::create([
            'tenant_id' => $t->id, 'name' => 'Bruxa', 'base_url' => self::M.'c.jpg',
            'views' => ['front' => self::M.'frente.jpg', 'back' => self::M.'costas.jpg'],
        ]);
        $chars = [['name' => 'Bruxa', 'visual_prompt' => 'mulher de capa escura', 'ref_url' => self::M.'c.jpg', 'character_id' => $c->id, 'status' => 'ready']];
        foreach (array_slice($nomes, 1) as $n) {
            $chars[] = ['name' => $n, 'visual_prompt' => "personagem $n", 'ref_url' => self::M."$n.jpg", 'status' => 'ready'];
        }

        return AnimationProject::factory()->create([
            'tenant_id' => $t->id,
            'elements' => [
                'characters' => $chars,
                'locations' => [['name' => 'Salão', 'visual_prompt' => 'salão de pedra', 'ref_url' => self::M.'l.jpg', 'status' => 'ready']],
                'props' => [],
            ],
            'storyboard' => [[
                'title' => 'Cena', 'action' => $imagePrompt, 'image_prompt' => $imagePrompt, 'video_prompt' => '',
                'characters' => $nomes, 'location' => 'Salão',
                'keyframe_url' => '', 'keyframe_status' => '', 'ref_url' => '',
                'audio_url' => '', 'video_url' => '', 'video_status' => '',
            ]],
        ]);
    }

    public function test_keyframe_de_costas_leva_a_vista_de_costas(): void
    {
        $payload = app(AnimationFlow::class)->framePayload($this->projeto('a bruxa sai do salão, vista de trás'), 0);

        $this->assertSame([self::M.'c.jpg', self::M.'l.jpg', self::M.'costas.jpg'], $payload['imageUrls']);
        $this->assertStringContainsString('ANGLE VIEW', $payload['prompt']);
    }

    public function test_keyframe_de_frente_nao_muda(): void
    {
        $payload = app(AnimationFlow::class)->framePayload($this->projeto('a bruxa encara a câmera'), 0);

        $this->assertSame([self::M.'c.jpg', self::M.'l.jpg'], $payload['imageUrls']);
        $this->assertStringNotContainsString('ANGLE VIEW', $payload['prompt']);
    }

    public function test_vista_e_a_primeira_a_sair_quando_estoura_o_cap(): void
    {
        $payload = app(AnimationFlow::class)->framePayload($this->projeto('todos de costas', ['Bruxa', 'P2', 'P3']), 0);

        $this->assertSame([self::M.'c.jpg', self::M.'P2.jpg', self::M.'P3.jpg', self::M.'l.jpg'], $payload['imageUrls']);
        $this->assertStringNotContainsString('ANGLE VIEW', $payload['prompt']);
    }
}
