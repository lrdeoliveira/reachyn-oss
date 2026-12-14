<?php

/**
 * 🤖 PILOTO AUTOMÁTICO do perfil.
 *
 * Nasce DESLIGADO: sem PILOTO_ATIVO=true o comando `reachyn:piloto-tique` não faz nada e as rotas
 * continuam servindo só para configurar e ver. Ligar é decisão explícita (gasta crédito sozinho).
 */
return [
    'ativo' => (bool) env('PILOTO_ATIVO', false),

    // Quantas vezes um passo pode falhar antes de a peça parar em "falhou". Depois disso só
    // volta a andar quando alguém clica "tentar de novo": o piloto nunca recomeça sozinho.
    'tentativas_max' => 2,

    // Fuso em que a semana do teto de gasto começa (segunda-feira 00:00). O gasto entra na semana
    // pela data da operação neste fuso, não pela data em que a peça foi aberta.
    'fuso' => env('PILOTO_FUSO', 'America/Sao_Paulo'),

    // Minutos até uma reserva de crédito órfã (a etapa morreu sem liberar) deixar de contar no
    // teto. Maior timeout de job de geração (~1.300 s) + folga.
    'reserva_ttl_min' => (int) env('PILOTO_RESERVA_TTL_MIN', 45),

    // Alerta de estoque: menos que isto de dias cobertos por vídeo agendado.
    'estoque_minimo_dias' => 3,

    // Espera máxima por etapa assíncrona antes de contar como falha (minutos).
    'espera_cenas_min' => 90,
    'espera_montagem_min' => 45,
    // Minutos de espera pela trilha da IA escolhida; depois disso a montagem gera a trilha ela mesma.
    'espera_trilha_min' => 15,

    // Antecedência mínima entre "aprovei" e a hora de publicar (minutos).
    'antecedencia_min' => 120,

    // Distância mínima entre os formatos da mesma peça quando o canal não tem um horário para cada um.
    'intervalo_formatos_min' => (int) env('PILOTO_INTERVALO_FORMATOS_MIN', 180),
];
