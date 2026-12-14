<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // O disco `media` é S3 e, nos testes, fica sem endpoint e sem credenciais. Cada exists()/
        // size() (ex.: Draft::imageMeta ao gravar na galeria) fazia o SDK procurar credenciais na
        // rede até estourar o tempo: 40 testes somavam ~346 s dos ~370 s da suíte, e ainda saíam
        // para a internet. Agora todo teste começa com o disco simulado (vazio); quem precisa de
        // arquivo nele grava com Storage::disk('media')->put() ou chama Storage::fake('media') de
        // novo, como já faziam (revisão de 2026-12-13).
        Storage::fake('media');
    }
}
