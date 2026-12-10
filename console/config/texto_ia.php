<?php

/*
 * Cobrança e limite das rotas de TEXTO por IA (roteiro, crítica, estrutura, prompts sugeridos,
 * leitura de referências, pesquisa, conversa com persona, decupagem...).
 *
 * POR QUE EXISTE: até 2026-12-10 parte dessas rotas chamava o engine sem debitar crédito e sem
 * teto próprio ("denial of wallet", baseline de segurança item 8). Toda chamada que gasta IA agora
 * reserva créditos antes, estorna se falhar e passa por um limite de frequência compartilhado.
 *
 * Os valores vêm do .env: mudar custo ou limite é editar o .env e recriar o contêiner, sem build
 * de imagem nova (o console não usa config:cache).
 */
return [
    // Créditos por chamada (1 crédito = US$ 0,005 de custo; o cliente paga US$ 0,00833).
    // Valem quando a rota NÃO usa o seletor de modelo de texto, ou quando o cliente não escolheu
    // um modelo numa rota em que o modelo é opcional. Com modelo escolhido, vale o
    // `gen_models.cost_credits` dele, igual às rotas de texto que já cobravam. 0 = não cobra.
    'custos' => [
        // Prompt sugerido de imagem/vídeo, roteiro em batidas sem modelo escolhido.
        'padrao' => (int) env('TEXTO_IA_CUSTO_PADRAO', 1),
        // Pesquisa web de conta paga (Tavily/Brave/Jina; o resumo por IA já é cobrado à parte
        // pelo modelo de texto). Conta em teste não paga: segue na cota diária de 10 pesquisas.
        'pesquisa' => (int) env('TEXTO_IA_CUSTO_PESQUISA', 1),
        // Pesquisa profunda (várias buscas + leitura + síntese). Só plano Studio.
        'pesquisa_profunda' => (int) env('TEXTO_IA_CUSTO_PESQUISA_PROFUNDA', 5),
        // Leitura por visão de até 6 imagens de referência da marca (briefing visual).
        'leitura_visual' => (int) env('TEXTO_IA_CUSTO_LEITURA_VISUAL', 2),
    ],

    // Limite de frequência compartilhado por TODAS as rotas de texto (throttle nomeado
    // `texto-ia`), somado ao limite próprio que cada rota já tinha.
    'limite' => [
        // Por usuário, por minuto.
        'por_minuto' => (int) env('TEXTO_IA_POR_MINUTO', 40),
        // Por organização (todas as marcas e usuários juntos), por hora.
        'por_hora' => (int) env('TEXTO_IA_POR_HORA', 600),
    ],
];
