<?php

namespace Tests\Unit;

use App\Services\PublishService;
use App\Support\SinalDeUso;
use PHPUnit\Framework\TestCase;

class AvisoIaTest extends TestCase
{
    public function test_campo_certo_por_rede(): void
    {
        $this->assertSame(['containsSyntheticMedia' => true], PublishService::avisoIa('youtube', true));
        $this->assertSame(['isAiGenerated' => true], PublishService::avisoIa('instagram', false));
        $this->assertSame(['isAiGenerated' => true], PublishService::avisoIa('facebook', true));
        $this->assertSame([], PublishService::avisoIa('facebook', false)); // foto: Meta não aplica
        $this->assertSame(['isAiGenerated' => true], PublishService::avisoIa('pinterest', false));
        $this->assertSame(['madeWithAi' => true], PublishService::avisoIa('twitter', false));
        $this->assertSame(['video_made_with_ai' => true], PublishService::avisoIa('tiktok', true));
        $this->assertSame([], PublishService::avisoIa('tiktok', false)); // foto-post recusa true
        foreach (['threads', 'linkedin', 'reddit'] as $sem) {
            $this->assertSame([], PublishService::avisoIa($sem, true), $sem);
        }
    }

    public function test_midia_de_ia_pela_origem(): void
    {
        $this->assertTrue(PublishService::midiaDeIa([['url' => 'x', 'model' => 'Imagem Pro']]));
        $this->assertTrue(PublishService::midiaDeIa([['url' => 'x']])); // gerada sem marca: declara
        $this->assertTrue(PublishService::midiaDeIa([['url' => 'x', 'origin' => 'upload', 'model' => 'z_image (servidor remoto)']]));
        $this->assertFalse(PublishService::midiaDeIa([['url' => 'x', 'origin' => 'upload']]));
        $this->assertFalse(PublishService::midiaDeIa([]));
    }

    public function test_aviso_de_fatos_reconhecido(): void
    {
        $this->assertTrue(SinalDeUso::temAvisoDeFatos(['texto ajustado', 'confira os fatos: “37%” não aparece nas fontes escolhidas']));
        $this->assertFalse(SinalDeUso::temAvisoDeFatos(['baixo embasamento nas fontes — revise os fatos']));
    }
}
