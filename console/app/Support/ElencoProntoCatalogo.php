<?php

namespace App\Support;

/**
 * Definição do elenco pronto. A fonte é ESTE arquivo: `elenco:gerar` sincroniza a tabela a partir
 * daqui e gera a imagem de quem ainda não tem. Mudou a descrição → `elenco:gerar --refazer=chave`.
 * Descrição em PT-BR: é o texto que o cliente vê no personagem copiado (as imagens saem igual).
 * Elenco variado de propósito: idades, etnias, profissões e estilos que cobrem os vídeos mais
 * pedidos (explicativo, comercial, história infantil, institucional).
 */
final class ElencoProntoCatalogo
{
    /** @return list<array{chave:string,nome:string,papel:string,estilo:string,descricao:string}> */
    public static function todos(): array
    {
        return [
            ['chave' => 'ana-apresentadora', 'nome' => 'Ana', 'papel' => 'Apresentadora — explica, convida, fecha a venda', 'estilo' => 'realista',
                'descricao' => 'Mulher brasileira de uns 30 e poucos anos, pele morena clara, cabelo castanho-escuro ondulado na altura dos ombros, sorriso simpático e confiante, olhos castanhos. Usa blazer acinturado amarelo-mostarda sobre camiseta branca lisa, calça jeans azul-escura reta e tênis branco. Argolas pequenas douradas.'],
            ['chave' => 'rafael-especialista', 'nome' => 'Rafael', 'papel' => 'Especialista — dá a explicação técnica com autoridade', 'estilo' => 'realista',
                'descricao' => 'Homem brasileiro de uns 45 anos, pele morena escura, cabelo preto curto grisalho nas têmporas, barba grisalha bem aparada, óculos retangulares pretos. Usa camisa social azul-clara com as mangas dobradas, calça chino grafite e sapato de couro marrom. Expressão calma e atenta.'],
            ['chave' => 'dona-lourdes', 'nome' => 'Dona Lourdes', 'papel' => 'Avó acolhedora — família, receita, memória', 'estilo' => 'realista',
                'descricao' => 'Avó brasileira de uns 70 anos, pele clara com sardas, cabelo branco curto e cacheado, sorriso gentil com rugas, óculos redondos de armação tartaruga. Usa cardigã lilás claro sobre blusa florida, saia longa azul-marinho e sapatilha preta confortável. Postura suave e animada.'],
            ['chave' => 'leo-jovem', 'nome' => 'Léo', 'papel' => 'Jovem curioso — o público que pergunta', 'estilo' => 'realista',
                'descricao' => 'Jovem brasileiro de uns 20 anos, pele negra, cabelo preto curto em twists, olhos expressivos, sorriso largo. Usa moletom verde-oliva largo com capuz, calça de moletom cinza-clara e tênis branco robusto, mochila pequena em um ombro.'],
            ['chave' => 'bia-cientista', 'nome' => 'Bia', 'papel' => 'Cientista — experimentos e curiosidades', 'estilo' => '3d',
                'descricao' => 'Menina de uns 10 anos em animação 3D estilizada, pele bronzeada clara, olhos castanhos grandes e curiosos, duas marias-chiquinhas escuras e volumosas com elásticos vermelhos, sorriso com um dente faltando. Usa jaleco branco grande com as mangas dobradas sobre camiseta vermelha, short azul, galocha amarela e óculos de proteção levantados na testa.'],
            ['chave' => 'pipoca-cachorro', 'nome' => 'Pipoca', 'papel' => 'Mascote — histórias infantis e marcas', 'estilo' => '3d',
                'descricao' => 'Filhote vira-lata pequeno em animação 3D estilizada, caramelo e branco, orelhas caídas com a esquerda sempre virada para cima, olhos grandes, redondos e escuros, linguinha rosa um pouco para fora, rabo curto e fofo. Usa bandana vermelha no pescoço com uma plaquinha redonda dourada.'],
            ['chave' => 'kai-heroi', 'nome' => 'Kai', 'papel' => 'Herói de aventura — ação e jornada', 'estilo' => 'anime',
                'descricao' => 'Adolescente de uns 16 anos em estilo anime, pele bronzeada, cabelo espetado azul-petróleo escuro com uma mecha branca, olhos âmbar determinados, cicatriz pequena na bochecha direita. Usa jaqueta curta azul-escura com detalhes laranja sobre camiseta preta, luvas sem dedos, calça cargo cinza, botas de cano alto laranja e um cachecol laranja comprido.'],
            ['chave' => 'sabia-narradora', 'nome' => 'Sabiá', 'papel' => 'Narradora de fábula — contos e lições', 'estilo' => 'aquarela',
                'descricao' => 'Sabiá-laranjeira em aquarela de livro infantil, peito laranja-amarronzado, asas e costas marrom-oliva, bico amarelo e anel amarelo em volta do olho, usando um cachecol verde de tricô e óculos redondos pequenos apoiados no bico. Expressão gentil e sábia.'],
        ];
    }
}
