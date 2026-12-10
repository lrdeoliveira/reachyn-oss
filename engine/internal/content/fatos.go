package content

import (
	"fmt"
	"regexp"
	"strings"
	"unicode"
)

// ✅ CHECAGEM MECÂNICA DE FATOS (2026-12-10, plano Physia R2).
//
// O redator recebe "use SOMENTE fatos do material", mas nada conferia. A nota de embasamento
// (rerank) mede se o texto PARECE com as fontes, não se o número está lá: um "crescimento de 37%"
// inventado passava com nota boa. Aqui a conferência é literal e sem modelo (custo zero):
// números com unidade, percentuais, anos e nomes próprios do texto precisam aparecer no material.
// O resultado é AVISO, nunca bloqueio — número por extenso, arredondamento e tradução geram falso
// positivo, então a tela aponta o trecho e o cliente decide.

var (
	reNumero = regexp.MustCompile(`\d+(?:[.,]\d+)*(?:\s?%)?`)
	// Nome próprio: palavra com inicial maiúscula (com acento) e pelo menos mais 2 letras,
	// encadeada com conectivos ("Banco do Brasil", "São Paulo").
	reNome     = regexp.MustCompile(`\p{Lu}[\p{L}'’-]{2,}(?:\s+(?:(?:de|da|do|das|dos|e|of|the)\s+)?\p{Lu}[\p{L}'’-]{2,})*`)
	reHashtag  = regexp.MustCompile(`[#@][\p{L}\p{N}_]+`)
	reURL      = regexp.MustCompile(`https?://\S+`)
	reSentenca = regexp.MustCompile(`(^|[.!?…:;]\s+|\n\s*|["“(]\s*)$`)
)

// Palavras que aparecem com maiúscula sem serem nome (começo de verso, ênfase, dia/mês).
var naoNome = map[string]bool{}

func init() {
	for _, w := range strings.Fields(`Você Vocês Isso Esse Essa Este Esta Isto Aqui Agora Hoje Ontem Amanhã Mas Porque Quando Como Onde Quem Qual Quais Não Sim Então Também Ainda Sempre Nunca Cada Todo Toda Todos Todas Nosso Nossa Seu Sua Meu Minha Dica Dicas Passo Bônus Atenção Importante Resumo Conclusão Fonte Fontes Leia Veja Saiba Comente Compartilhe Salve Siga Clique Link Bio
		Segunda Terça Quarta Quinta Sexta Sábado Domingo Janeiro Fevereiro Março Abril Maio Junho Julho Agosto Setembro Outubro Novembro Dezembro
		The This That You Your Our And But How What Why When Where Who Tip Tips Step Read Follow Share Save Comment`) {
		naoNome[w] = true
	}
}

var semAcento = strings.NewReplacer(
	"á", "a", "à", "a", "â", "a", "ã", "a", "ä", "a", "é", "e", "è", "e", "ê", "e", "ë", "e",
	"í", "i", "ì", "i", "î", "i", "ï", "i", "ó", "o", "ò", "o", "ô", "o", "õ", "o", "ö", "o",
	"ú", "u", "ù", "u", "û", "u", "ü", "u", "ç", "c", "ñ", "n", "’", "'",
)

// normFato deixa texto comparável: minúsculas, sem acento, espaços simples.
func normFato(s string) string {
	return strings.Join(strings.Fields(semAcento.Replace(strings.ToLower(s))), " ")
}

// digitosDe reduz um número ao que importa para comparar: só os dígitos. "1.500", "1,500" e
// "1500" viram "1500"; "6,2%" e "6.2" viram "62". Trocar separador ou escrever o % de outro jeito
// não é inventar dado; o risco aceito é "6,2" casar com "62" (aviso a menos, nunca a mais).
func digitosDe(n string) string {
	return strings.Map(func(r rune) rune {
		if r >= '0' && r <= '9' {
			return r
		}
		return -1
	}, n)
}

// FatosSemLastro devolve os números e nomes do texto que NÃO aparecem no material, na ordem em
// que aparecem e sem repetição. Material vazio = nada a conferir. A palavra-chave do tema conta
// como material (o número/nome do próprio tema não é invenção).
func FatosSemLastro(texto, material, keyword string) []string {
	if strings.TrimSpace(material) == "" || strings.TrimSpace(texto) == "" {
		return nil
	}
	limpo := reURL.ReplaceAllString(reHashtag.ReplaceAllString(texto, " "), " ")
	mat := material + "\n" + keyword
	matNorm := normFato(mat)
	numerosDoMaterial := map[string]bool{}
	for _, m := range reNumero.FindAllString(mat, -1) {
		numerosDoMaterial[digitosDe(m)] = true
	}

	visto := map[string]bool{}
	var out []string
	add := func(s string) {
		if !visto[s] {
			visto[s] = true
			out = append(out, s)
		}
	}

	for _, m := range reNumero.FindAllString(limpo, -1) {
		n := strings.TrimSpace(m)
		dig := strings.NewReplacer(".", "", ",", "", "%", "", " ", "").Replace(n)
		// Números pequenos sem % são estrutura do post ("3 dicas", "passo 2"), não dado.
		if !strings.Contains(n, "%") && len(dig) <= 1 {
			continue
		}
		if len(dig) == 2 && !strings.Contains(n, "%") && !strings.ContainsAny(n, ".,") && dig < "11" {
			continue
		}
		if !numerosDoMaterial[dig] {
			add(strings.ReplaceAll(n, " %", "%"))
		}
	}

	for _, loc := range reNome.FindAllStringIndex(limpo, -1) {
		nome := limpo[loc[0]:loc[1]]
		// Primeira palavra de frase/verso tem maiúscula por gramática: só conta se o nome tiver
		// mais de uma palavra (aí o resto da sequência é nome de verdade).
		inicio := reSentenca.MatchString(limpo[:loc[0]])
		palavras := strings.Fields(nome)
		if inicio {
			if len(palavras) == 1 {
				continue
			}
			if naoNome[palavras[0]] {
				nome = strings.Join(palavras[1:], " ")
				palavras = palavras[1:]
				if len(palavras) == 1 && !unicode.IsUpper([]rune(palavras[0])[0]) {
					continue
				}
			}
		}
		if len(palavras) == 1 && naoNome[palavras[0]] {
			continue
		}
		if !strings.Contains(matNorm, normFato(nome)) {
			// nome composto: basta a palavra mais longa aparecer ("Harvard" em "Universidade Harvard")
			achou := false
			if len(palavras) > 1 {
				for _, p := range palavras {
					if len([]rune(p)) >= 5 && strings.Contains(matNorm, normFato(p)) {
						achou = true
						break
					}
				}
			}
			if !achou {
				add(nome)
			}
		}
	}
	return out
}

// avisoFatos transforma a lista em UMA sinalização legível para a tela (até 4 itens).
func avisoFatos(itens []string) string {
	if len(itens) == 0 {
		return ""
	}
	mostra := itens
	resto := ""
	if len(mostra) > 4 {
		mostra = mostra[:4]
		resto = fmt.Sprintf(" e mais %d", len(itens)-4)
	}
	q := make([]string, len(mostra))
	for i, s := range mostra {
		q[i] = "“" + s + "”"
	}
	verbo := "não aparece"
	if len(itens) > 1 {
		verbo = "não aparecem"
	}
	return "confira os fatos: " + strings.Join(q, ", ") + resto + " " + verbo + " nas fontes escolhidas"
}
