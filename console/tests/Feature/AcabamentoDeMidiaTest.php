<?php

namespace Tests\Feature;

use App\Jobs\GenerateVideoJob;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Acabamento depois da geração (geral de 2026-12-11): volume tratado em música e narração,
 * títulos por código e volume no clipe do Motion. Falhou o acabamento = fica o original, porque a
 * geração já foi paga.
 */
class AcabamentoDeMidiaTest extends TestCase
{
    private const ORIGINAL = 'https://s3.example.com/public/reachyn/videos/clipe.mp4';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ffmpeg.url' => 'http://ffmpeg.test', 'services.ffmpeg.token' => 'tok']);
    }

    public function test_clipe_com_titulos_usa_o_arquivo_acabado(): void
    {
        Http::fake(['ffmpeg.test/finish-clip' => Http::response(['url' => 'https://s3.example.com/public/reachyn/video/acabado.mp4'])]);

        $url = GenerateVideoJob::acabarClipe(self::ORIGINAL, ['itens' => [['texto' => 'Oi']]]);

        $this->assertSame('https://s3.example.com/public/reachyn/video/acabado.mp4', $url);
        Http::assertSent(fn ($r) => $r->url() === 'http://ffmpeg.test/finish-clip'
            && $r->header('X-Service-Token')[0] === 'tok'
            && $r['titulos']['itens'][0]['texto'] === 'Oi');
    }

    public function test_acabamento_que_falha_mantem_o_clipe_original(): void
    {
        Http::fake(['ffmpeg.test/*' => Http::response(['error' => 'x'], 500)]);

        $this->assertSame(self::ORIGINAL, GenerateVideoJob::acabarClipe(self::ORIGINAL, null));
    }

    public function test_audio_sem_duracao_ainda_passa_pelo_volume(): void
    {
        Http::fake(['ffmpeg.test/trim-audio' => Http::response(['url' => 'https://s3.example.com/a.mp3'])]);

        $this->assertSame('https://s3.example.com/a.mp3', GenerateVideoJob::cortarAudio('https://s3.example.com/b.mp3', 0));
        Http::assertSent(fn ($r) => $r['seconds'] === 0);
    }
}
