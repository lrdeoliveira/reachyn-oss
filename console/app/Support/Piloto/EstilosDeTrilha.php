<?php

namespace App\Support\Piloto;

/**
 * Estilos prontos de trilha de fundo: o que as IAs de música fazem bem como cama de narração.
 * O nome aparece na tela; o pedido (em inglês, sem vocais) é o que vai para a IA. A amostra de
 * cada estilo é gerada uma vez por IA e fica guardada na galeria.
 */
final class EstilosDeTrilha
{
    private const SEM_VOZ = ', instrumental only, no vocals, no lyrics, steady background bed that leaves room for a narrator';

    /** @var array<string,array{nome:string,pedido:string}> */
    public const LISTA = [
        'documental' => ['nome' => 'Documental', 'pedido' => 'modern documentary underscore, soft pulsing strings and light piano, curious and thoughtful'],
        'piano' => ['nome' => 'Piano minimalista', 'pedido' => 'minimalist solo piano, slow gentle arpeggios, intimate and calm'],
        'tecnologia' => ['nome' => 'Tecnologia', 'pedido' => 'clean tech electronic, soft synth plucks and light beat, modern and optimistic'],
        'inspirador' => ['nome' => 'Inspirador', 'pedido' => 'uplifting corporate inspirational, warm guitars and piano, gradual build, hopeful'],
        'lofi' => ['nome' => 'Lo-fi', 'pedido' => 'lo-fi hip hop beat, mellow electric piano, vinyl warmth, relaxed'],
        'cinema' => ['nome' => 'Cinematográfica', 'pedido' => 'cinematic orchestral score, emotional strings and soft brass, slow build'],
        'suspense' => ['nome' => 'Suspense', 'pedido' => 'dark suspense underscore, low drones, sparse piano notes, tense and mysterious'],
        'acustico' => ['nome' => 'Acústica', 'pedido' => 'acoustic folk, fingerpicked guitar and light percussion, warm and friendly'],
        'jazz' => ['nome' => 'Jazz suave', 'pedido' => 'smooth jazz trio, brushed drums, upright bass and mellow piano, laid back'],
        'ambiente' => ['nome' => 'Ambiente', 'pedido' => 'ambient atmospheric pads, slow evolving textures, airy and contemplative'],
        'animado' => ['nome' => 'Animada', 'pedido' => 'upbeat pop, bright synths, handclaps and driving beat, energetic and fun'],
        'hiphop' => ['nome' => 'Hip-hop', 'pedido' => 'hip hop beat, punchy drums, deep bass and simple melodic loop, confident'],
        'synthwave' => ['nome' => 'Synthwave', 'pedido' => 'synthwave, retro analog synths, steady drum machine, nostalgic night drive'],
        'brasil' => ['nome' => 'Brasileira leve', 'pedido' => 'light bossa nova, nylon guitar, soft percussion and warm bass, sunny and relaxed'],
    ];

    public static function pedido(string $chave): ?string
    {
        return isset(self::LISTA[$chave]) ? self::LISTA[$chave]['pedido'].self::SEM_VOZ : null;
    }

    /** @return array<int,array{chave:string,nome:string,pedido:string}> */
    public static function paraTela(): array
    {
        $out = [];
        foreach (self::LISTA as $chave => $e) {
            $out[] = ['chave' => $chave, 'nome' => $e['nome'], 'pedido' => (string) self::pedido($chave)];
        }

        return $out;
    }
}
