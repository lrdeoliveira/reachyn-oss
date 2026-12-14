<?php

namespace App\Support\Piloto;

/**
 * Regras de roteiro do piloto: a identidade do canal (público, tom, o que não abordar) e o
 * ofício de vídeo curto, em texto que vai junto do pedido de roteiro (`script_rules`, teto de
 * 2000 caracteres). Somam-se às regras da casa; não as substituem.
 */
final class RegrasDoCanal
{
    /** @param array{publico?:string,tom?:string,evitar?:array<int,string>,regras?:array<int,string>} $cfg */
    public static function roteiro(string $assunto, array $cfg, bool $comFontes): string
    {
        $r = trim($assunto) !== '' ? ['Canal sobre '.trim($assunto).'.'] : [];
        if (($p = trim((string) ($cfg['publico'] ?? ''))) !== '') {
            $r[] = "Fale para este público: {$p}.";
        }
        if (($t = trim((string) ($cfg['tom'] ?? ''))) !== '') {
            $r[] = "Tom de voz: {$t}.";
        }
        $evitar = array_values(array_filter(array_map('trim', (array) ($cfg['evitar'] ?? []))));
        if ($evitar !== []) {
            $r[] = 'Nunca aborde: '.implode('; ', $evitar).'.';
        }
        // O que o dono ensinou ao piloto vem antes do ofício, para não ser cortado no teto.
        if (($aprendido = Aprendizados::noRoteiro(array_values((array) ($cfg['regras'] ?? [])))) !== '') {
            $r[] = $aprendido;
        }
        $r[] = 'Escolha UM ângulo para o tema e mantenha-o do começo ao fim; não tente cobrir tudo.';
        $r[] = 'A primeira cena prende em até 3 segundos: abra com um fato concreto, um número ou uma pergunta que o público faria, nunca com saudação ou apresentação do canal.';
        $r[] = 'No meio do vídeo, reabra a curiosidade uma vez (uma virada, um "só que", um dado que contraria o esperado).';
        $r[] = 'Cada cena diz uma ideia só, em frase de fala (curta, na ordem direta), que se entende sem ver a tela.';
        $r[] = 'A última cena conclui a ideia e, se pedir algo, pede uma coisa só.';
        $r[] = $comFontes
            ? 'Use só fatos, números e nomes que estão no material fornecido; o que não estiver lá fica de fora.'
            : 'Sem material de pesquisa: não cite números, datas, estudos nem nomes de pessoas ou empresas como fato.';
        $r[] = 'Escreva números por extenso quando forem falados e evite sigla que a voz não saiba ler.';

        return mb_substr(implode("\n", $r), 0, 2000);
    }
}
