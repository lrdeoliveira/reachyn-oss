<?php

namespace Tests\Feature;

use App\Models\Character;
use App\Services\ModelSheetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 📋 Model sheet — pedidos do dono em 2026-12-09, vistos na ficha da MEL (cadela dachshund):
 *  - as 7 pranchas saem no pacote padrão (câmera e iluminação deixaram de ser botão à parte);
 *  - bicho de quatro patas usa célula PAISAGEM (o perfil saía cortado na célula retrato);
 *  - "dormindo" é com a cabeça no chão;
 *  - iluminação tem 12 luzes;
 *  - sexo dito no lock é AFIRMADO no pedido e vai ao engine para o juiz conferir.
 */
class ModelSheetPranchasTest extends TestCase
{
    use RefreshDatabase;

    private function mel(array $extra = []): Character
    {
        return new Character($extra + [
            'name' => 'Mel',
            'style' => 'realistic',
            'lock' => 'Female Dachshund, short red coat, long body. NO male anatomy, no visible genitalia.',
            'description' => 'cadela salsicha',
            'base_url' => 'https://example.com/media/mel-base.jpg',
        ]);
    }

    private function grupos(Character $c): array
    {
        return $this->app->make(ModelSheetService::class)->groups($c, ['subject' => 'animal', 'accessories' => ['red collar']], 'pt-BR');
    }

    public function test_pacote_padrao_tem_as_sete_pranchas(): void
    {
        $this->assertSame(
            ['angles', 'head', 'poses', 'accessories', 'palette', 'shots', 'lighting'],
            array_keys($this->grupos($this->mel())),
        );
        $this->assertSame(ModelSheetService::KINDS, ModelSheetService::REGEN_KINDS);
    }

    public function test_quadrupede_usa_celula_paisagem_sem_recorte_automatico(): void
    {
        $g = $this->grupos($this->mel());
        foreach (['angles', 'poses'] as $k) {
            $this->assertSame('4:3', $g[$k]['aspect'], $k);
            $this->assertSame(3, $g[$k]['cols'], $k);
            $this->assertArrayNotHasKey('trim', $g[$k], $k);
            foreach ($g[$k]['shots'] as $sh) {
                $this->assertStringContainsString('NOTHING is cropped by the image edge', $sh['prompt'], $k.' / '.$sh['label']);
            }
        }
    }

    public function test_pessoa_continua_em_celula_retrato(): void
    {
        $c = $this->mel(['lock' => 'A woman, 30 years old, brown hair', 'description' => 'mulher']);
        $g = $this->app->make(ModelSheetService::class)->groups($c, ['subject' => 'human'], 'pt-BR');
        $this->assertSame('3:4', $g['angles']['aspect']);
        $this->assertSame(4, $g['angles']['cols']);
    }

    public function test_dormindo_e_com_a_cabeca_no_chao(): void
    {
        $poses = collect($this->grupos($this->mel())['poses']['shots'])->keyBy('label');
        $this->assertStringContainsString('whole head resting ON THE FLOOR', $poses['DORMINDO']['prompt']);
        $this->assertStringContainsString('the head is NOT raised', $poses['DORMINDO']['prompt']);
        $this->assertStringNotContainsString('curled up', $poses['DORMINDO']['prompt']);
    }

    public function test_iluminacao_tem_doze_luzes_e_camera_nove_planos(): void
    {
        $g = $this->grupos($this->mel());
        $this->assertCount(12, $g['lighting']['shots']);
        $this->assertCount(9, $g['shots']['shots']);
        $labels = array_column($g['lighting']['shots'], 'label');
        foreach (['REMBRANDT', 'BORBOLETA', 'CONTRALUZ (RECORTE)', 'HORA DOURADA', 'NOITE (LUAR)'] as $l) {
            $this->assertContains($l, $labels);
        }
        // Bicho não tem "da cintura para cima".
        $this->assertStringNotContainsString('waist', $g['shots']['shots'][0]['prompt']);
    }

    public function test_sexo_do_lock_ignora_clausula_negada(): void
    {
        $this->assertSame('female', ModelSheetService::sexOf($this->mel()));
        $this->assertSame('male', ModelSheetService::sexOf($this->mel(['lock' => 'Male beagle', 'description' => 'cachorro macho'])));
        $this->assertSame('', ModelSheetService::sexOf($this->mel(['lock' => 'A red fox, no male anatomy', 'description' => 'raposa'])));
        $this->assertSame('female', ModelSheetService::sexOf($this->mel(['lock' => 'dachshund', 'description' => 'uma cadela salsicha'])));
    }

    public function test_sexo_e_afirmado_no_pedido_e_enviado_ao_engine(): void
    {
        $c = $this->mel();
        $g = $this->grupos($c);
        $this->assertStringContainsString('this character is FEMALE', $g['poses']['shots'][0]['prompt']);
        $this->assertStringNotContainsString('if it shows a male keep it male', $g['poses']['shots'][0]['prompt']);

        Http::fake([
            '*compose-sheet*' => Http::response(['url' => 'https://s3/folha.jpg'], 200),
            '*' => Http::response(['url' => 'https://s3/shot.jpg'], 200),
        ]);
        $svc = $this->app->make(ModelSheetService::class);
        $svc->buildSheet($c, $g['poses']);
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/image') && ($req['sex'] ?? null) === 'female');
        Http::assertSent(fn ($req) => str_contains($req->url(), 'compose-sheet') && $req['aspect'] === '4:3' && $req['trim'] === false);

        // Item em flat-lay não tem corpo: não liga o juiz.
        $svc->buildSheet($c, ['kind' => 'accessories', 'cols' => 3, 'aspect' => '3:4', 'title' => 't',
            'shots' => [['label' => 'COLEIRA', 'product' => true, 'prompt' => 'only the item']]]);
        Http::assertSent(fn ($req) => str_contains($req->url(), '/v1/image') && $req['prompt'] === 'only the item' && ! isset($req['sex']));
    }

    /** Quadro que volta vazio é refeito em mais de uma passada antes de virar buraco na prancha. */
    public function test_quadro_vazio_e_refeito_ate_duas_vezes(): void
    {
        $n = 0;
        Http::fake(function ($req) use (&$n) {
            if (str_contains($req->url(), 'compose-sheet')) {
                return Http::response(['url' => 'https://s3/folha.jpg'], 200);
            }

            // 1ª chamada (lote) e 2ª (1º retry) falham; a 3ª (2º retry) vinga.
            return ++$n < 3 ? Http::response(['error' => 'engine reiniciando'], 502) : Http::response(['url' => 'https://s3/ok.jpg'], 200);
        });
        $res = $this->app->make(ModelSheetService::class)->buildSheet($this->mel(), ['kind' => 'shots', 'cols' => 3, 'aspect' => '16:9', 'title' => 't',
            'shots' => [['label' => 'CLOSE', 'prompt' => 'close-up']]]);
        $this->assertSame(0, $res['failed']);
        $this->assertSame('https://s3/folha.jpg', $res['url']);
    }
}
