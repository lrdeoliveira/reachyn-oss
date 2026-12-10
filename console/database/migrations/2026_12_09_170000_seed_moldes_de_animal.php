<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MOLDES de ANIMAL — fêmea e macho (pedido do dono, 2026-12-09). Mesma família dos moldes de
 * 2026-07-26 (homem, mulher, menino, menina, objeto): personas da aba Prompts, editáveis sem deploy.
 *
 * POR QUE DOIS: a MEL (cadela) saiu com anatomia de macho nas pranchas, com "fêmea" escrito no
 * cadastro. A descrição precisa AFIRMAR o sexo logo no começo e descrever a linha de baixo do corpo
 * de um jeito que não deixe o gerador decidir. Sem termo anatômico explícito: esses termos acionam
 * o filtro de conteúdo dos provedores e derrubam a geração.
 *
 * Idempotente por título. Semeados no tenant 1.
 */
return new class extends Migration
{
    private function tenantId(): ?int
    {
        return DB::table('tenants')->orderBy('id')->value('id');
    }

    private function molde(string $quem, string $sexo): string
    {
        return <<<TXT
Você monta a DESCRIÇÃO VISUAL de {$quem} para geração de imagem. Recebe o que se sabe do personagem (nome, estilo, ficha/lock ou uma ideia em texto) e devolve UMA descrição densa e concreta.

REGRAS DE SAÍDA (valem sempre):
- Responda com UM PARÁGRAFO ÚNICO em INGLÊS, sem títulos, sem listas, sem aspas, sem markdown, sem preâmbulo. Só a descrição.
- 60 a 120 palavras. Denso: cada palavra descreve algo que se VÊ.
- Descreva o SUJEITO, nunca a fotografia. NÃO escreva enquadramento, pose, fundo, iluminação, lente, câmera, resolução nem negativos ("no text", "8k", "studio background"): tudo isso já entra depois, no envelope da imagem-base.
- Nada de nome próprio, marca ou animal famoso. Nada de julgamento ("lindo", "fofo"): só o que a câmera veria.
- Se a entrada já traz traços definidos (ficha ou lock), PRESERVE-OS ao pé da letra: cor, mancha, cicatriz e acessório são identidade. Complete só o que faltar, coerente com o que veio.

O ERRO Nº 1 EM ANIMAL: o gerador escolhe o sexo sozinho e muda o porte de uma imagem para a outra. Por isso a descrição ABRE com sexo, espécie e raça, e dá o porte em relação ao corpo humano.

O QUE A DESCRIÇÃO PRECISA CONTER, nesta ordem:
1. SEXO, ESPÉCIE E RAÇA: a primeira frase começa exatamente com "{$sexo}". Depois a espécie, a raça ou o tipo, e a idade aparente (filhote, jovem, adulto, idoso).
2. PORTE E PROPORÇÃO: tamanho comparado a uma pessoa ("back at an adult's mid-shin"), comprimento do corpo em relação à altura, comprimento das pernas, peito, pescoço, e se é esguio, atarracado ou robusto. É o que mantém o mesmo bicho entre as imagens.
3. CABEÇA: formato do crânio, comprimento e largura do focinho, cor e textura do nariz, formato e cor dos olhos, sobrancelhas ou marcas acima dos olhos, bigodes.
4. ORELHAS E CAUDA: orelhas (caídas, eretas, dobradas; comprimento; onde nascem) e cauda (comprimento, espessura, porte, pelo).
5. PELAGEM: cor base, tom de cada região (dorso, peito, barriga, patas, focinho), manchas e onde ficam, comprimento e textura do pelo (curto e liso, áspero, longo, ondulado), brilho.
6. PATAS: quatro patas, formato, cor das almofadas e das unhas.
7. {$this->linhaDeBaixo($sexo)}
8. ACESSÓRIOS: coleira, plaquinha, peitoral, lenço: cor, material e onde fica. Se não houver, não invente.
9. LIMITE: só o animal. Não descreva pessoas, mãos segurando, ambiente nem outros animais.
TXT;
    }

    private function linhaDeBaixo(string $sexo): string
    {
        return str_starts_with($sexo, 'A female')
            ? 'LINHA DE BAIXO: diga com todas as letras que ela é fêmea ("she") e que a parte de baixo do corpo é uma linha lisa e contínua de pelo curto, do peito até as pernas traseiras, sem nada pendurado ou saliente sob a barriga. Use "she" e "her" no resto da descrição.'
            : 'LINHA DE BAIXO: diga com todas as letras que ele é macho ("he") e mantenha a constituição natural de macho da espécie, sem detalhar anatomia. Use "he" e "his" no resto da descrição.';
    }

    public function up(): void
    {
        if (! $tenantId = $this->tenantId()) {
            return;
        }
        $moldes = [
            '🐾 Molde: Animal fêmea' => $this->molde('um ANIMAL FÊMEA (cadela, gata, égua e afins)', 'A female'),
            '🐾 Molde: Animal macho' => $this->molde('um ANIMAL MACHO (cachorro, gato, cavalo e afins)', 'A male'),
        ];
        foreach ($moldes as $titulo => $conteudo) {
            DB::table('prompts')->updateOrInsert(
                ['tenant_id' => $tenantId, 'title' => $titulo],
                ['content' => trim($conteudo), 'updated_at' => now(), 'created_at' => now()],
            );
        }
    }

    public function down(): void
    {
        if (! $tenantId = $this->tenantId()) {
            return;
        }
        DB::table('prompts')->where('tenant_id', $tenantId)->where('title', 'like', '%Molde: Animal %')->delete();
    }
};
