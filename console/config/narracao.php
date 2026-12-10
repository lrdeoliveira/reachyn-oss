<?php

/**
 * Narração (voz) — padrões por formato. A live do Antares (2026-12-10) sugere short mais rápido
 * (ele cita 1,1–1,3×); o motor de voz aceita de 0,7 a 1,2. Padrão conservador; cada perfil pode
 * sobrescrever na tela Pronúncia e voz.
 */
return [
    'velocidade' => [
        'curto' => (float) env('NARRACAO_VELOCIDADE_CURTO', 1.15), // vertical (9:16, 1:1, 4:5)
        'longo' => (float) env('NARRACAO_VELOCIDADE_LONGO', 1.0),  // horizontal (16:9)
    ],
];
