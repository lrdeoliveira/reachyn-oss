<?php

namespace App\Rules;

use App\Http\Controllers\Api\StudioController;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * URL de mídia que o SERVIDOR vai buscar depois (referência de geração, foto de personagem,
 * âncora de plano): só do nosso armazenamento, ou caminho interno "/api/…" (auditoria de
 * 2026-12-10).
 *
 * Sem isto o cliente gravava qualquer endereço e o console/engine ia buscá-lo de dentro da rede
 * (SSRF: serviços internos, metadados da nuvem), e um "javascript:" salvo virava link clicável
 * na tela. Vazio passa: é o jeito de limpar o campo.
 */
class MidiaDaCasa implements ValidationRule
{
    public static function aceita(?string $url): bool
    {
        $url = trim((string) $url);
        if ($url === '') {
            return true;
        }
        // Caminho interno servido por nós mesmos; "//host" e "/\host" são endereços externos disfarçados.
        if (preg_match('#^/api/[A-Za-z0-9._~%/\-]+(\?[A-Za-z0-9._~%&=\-]*)?$#', $url) && ! str_contains($url, '..')) {
            return true;
        }

        return StudioController::isOwnMediaUrl($url);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::aceita($value)) {
            $fail('Use uma imagem do seu acervo (envie o arquivo ou escolha da galeria).');
        }
    }
}
