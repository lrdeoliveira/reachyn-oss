<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Profile;
use App\Support\CanalDoPerfil;
use PHPUnit\Framework\TestCase;

final class CanalDoPerfilStyleTest extends TestCase
{
    public function test_normalizar_style_spec_e_helpers_de_reuso(): void
    {
        $spec = CanalDoPerfil::normalizarStyleSpec([
            'nome' => 'Abismo Azul',
            'paleta' => ['bg' => '#0a192f', 'primary' => 'invalida', 'accent' => '#38bdf8', 'text' => '#ffffff'],
            'diretriz_imagem' => 'Deep ocean flat vector with crisp rim light.',
            'diretriz_video' => 'Slow continuous push-in.',
            'nao_copiar' => ['logo da referência', ''],
        ]);

        $this->assertNotNull($spec);
        $this->assertSame('#0A192F', $spec['paleta']['bg']);
        $this->assertSame('#1E293B', $spec['paleta']['primary']);
        $this->assertSame(['logo da referência'], $spec['nao_copiar']);

        $profile = new Profile(['canal' => ['style_spec' => $spec]]);
        $prompt = CanalDoPerfil::promptDoEstilo($profile);
        $this->assertStringContainsString('Deep ocean flat vector', $prompt);
        $this->assertStringContainsString('#0A192F', $prompt);

        $tema = CanalDoPerfil::temaLegenda($profile);
        $this->assertSame('#FFFFFF', $tema['subtitle_color']);
        $this->assertSame('#38BDF8', $tema['subtitle_accent_color']);
        $this->assertSame('#0A192F', $tema['subtitle_border_color']);
    }
}
