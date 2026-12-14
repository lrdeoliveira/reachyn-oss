<?php

namespace App\Support\Piloto;

/**
 * Estados de uma peça do piloto e as passagens permitidas entre eles.
 *
 * O piloto anda sozinho nos estados AUTOMATICOS; para nos portões (ESPERAM) até o dono aprovar
 * (dois sempre; o dos quadros só com conferir_quadros ligado); e nunca sai sozinho de um estado PARADO.
 */
final class Estados
{
    public const TEMA = 'tema';

    public const FONTES = 'fontes';

    public const ROTEIRO = 'roteiro';

    public const AGUARDANDO_ROTEIRO = 'aguardando_roteiro';

    public const PRODUCAO = 'producao';

    /** Opcional (config conferir_quadros): os quadros parados de cada cena esperam o sim antes dos clipes. */
    public const AGUARDANDO_QUADROS = 'aguardando_quadros';

    public const VITRINE = 'vitrine';

    public const AGUARDANDO_PACOTE = 'aguardando_pacote';

    public const ESTOQUE = 'estoque';

    public const AGENDADA = 'agendada';

    public const PUBLICADA = 'publicada';

    public const FALHOU = 'falhou';

    public const RECUSADA = 'recusada';

    public const AUTOMATICOS = [self::TEMA, self::FONTES, self::ROTEIRO, self::PRODUCAO, self::VITRINE, self::ESTOQUE, self::AGENDADA];

    public const ESPERAM = [self::AGUARDANDO_ROTEIRO, self::AGUARDANDO_QUADROS, self::AGUARDANDO_PACOTE];

    public const PARADOS = [self::PUBLICADA, self::FALHOU, self::RECUSADA];

    /** Ainda vai virar vídeo publicado: conta para a cadência e para o estoque. */
    public const VIVOS = [
        self::TEMA, self::FONTES, self::ROTEIRO, self::AGUARDANDO_ROTEIRO, self::PRODUCAO, self::AGUARDANDO_QUADROS,
        self::VITRINE, self::AGUARDANDO_PACOTE, self::ESTOQUE, self::AGENDADA,
    ];

    /** Antes do primeiro portão: só um por vez (cada um custa uma chamada de texto). */
    public const ANTES_DO_ROTEIRO = [self::TEMA, self::FONTES, self::ROTEIRO];

    /** Onde o dono pode cancelar a peça. Agendada fica de fora: já tem publicação marcada na agenda. */
    public const CANCELAVEIS = [
        self::TEMA, self::FONTES, self::ROTEIRO, self::AGUARDANDO_ROTEIRO, self::PRODUCAO, self::AGUARDANDO_QUADROS,
        self::VITRINE, self::AGUARDANDO_PACOTE, self::ESTOQUE, self::FALHOU,
    ];

    public const NOMES = [
        self::TEMA => 'Escolhendo o tema',
        self::FONTES => 'Pesquisando as fontes',
        self::ROTEIRO => 'Escrevendo o roteiro',
        self::AGUARDANDO_ROTEIRO => 'Roteiro esperando o seu sim',
        self::PRODUCAO => 'Produzindo o vídeo',
        self::AGUARDANDO_QUADROS => 'Quadros das cenas esperando o seu sim',
        self::VITRINE => 'Montando título e descrição',
        self::AGUARDANDO_PACOTE => 'Vídeo pronto esperando o seu sim',
        self::ESTOQUE => 'Aprovado, entrando na agenda',
        self::AGENDADA => 'Agendado',
        self::PUBLICADA => 'Publicado',
        self::FALHOU => 'Parou com erro',
        self::RECUSADA => 'Recusado',
    ];

    private const PASSAGENS = [
        self::TEMA => [self::FONTES, self::ROTEIRO],
        self::FONTES => [self::ROTEIRO],
        self::ROTEIRO => [self::AGUARDANDO_ROTEIRO],
        // Volta para ROTEIRO quando o dono troca o estilo no portão entre Vox e não Vox.
        self::AGUARDANDO_ROTEIRO => [self::PRODUCAO, self::RECUSADA, self::ROTEIRO],
        self::PRODUCAO => [self::VITRINE, self::AGUARDANDO_QUADROS],
        self::AGUARDANDO_QUADROS => [self::PRODUCAO, self::RECUSADA],
        self::VITRINE => [self::AGUARDANDO_PACOTE],
        self::AGUARDANDO_PACOTE => [self::ESTOQUE, self::RECUSADA],
        self::ESTOQUE => [self::AGENDADA],
        // RECUSADA: o dono cancelou todos os formatos na Agenda (PilotoMotor::sincronizarAgenda).
        self::AGENDADA => [self::PUBLICADA, self::RECUSADA],
    ];

    public static function pode(string $de, string $para): bool
    {
        if ($para === self::FALHOU) {
            return in_array($de, self::AUTOMATICOS, true);
        }

        return in_array($para, self::PASSAGENS[$de] ?? [], true);
    }
}
