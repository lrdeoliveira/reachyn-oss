package content

import (
	"reflect"
	"strings"
	"testing"
)

func TestFatosSemLastro(t *testing.T) {
	material := `Segundo o IBGE, o desemprego caiu para 6,2% em 2025. A pesquisa da Universidade Harvard
ouviu 1.500 pessoas em São Paulo. O Banco Central manteve a Selic.`
	casos := []struct {
		nome, texto string
		quer        []string
	}{
		{"tudo com lastro", "O desemprego caiu para 6,2% em 2025, diz o IBGE.\nHarvard ouviu 1500 pessoas em São Paulo.", nil},
		{"percentual inventado", "O desemprego caiu 37% segundo o IBGE.", []string{"37%"}},
		{"separador trocado", "Foram 1,500 entrevistados.", nil},
		{"estrutura do post não conta", "3 dicas para economizar.\nPasso 2: anote tudo.", nil},
		{"nome inventado", "Um estudo de Stanford mostrou o contrário.", []string{"Stanford"}},
		{"nome no começo do verso não conta", "Economize todo mês.\nGuarde o troco.", nil},
		{"nome composto no começo conta", "Banco Central manteve a Selic.", nil},
		{"hashtag e link ignorados", "Leia mais #Economia2030 https://exemplo.com/99", nil},
		{"palavra-chave vale como material", "Tudo sobre Nubank em 2030.", nil},
		{"ano inventado", "Em 2019 o cenário era outro.", []string{"2019"}},
	}
	for _, c := range casos {
		got := FatosSemLastro(c.texto, material, "Nubank 2030")
		if !reflect.DeepEqual(got, c.quer) {
			t.Errorf("%s: quer %v, veio %v", c.nome, c.quer, got)
		}
	}
	if FatosSemLastro("37% de tudo", "", "") != nil {
		t.Error("sem material não deveria conferir nada")
	}
}

func TestAvisoFatos(t *testing.T) {
	if avisoFatos(nil) != "" {
		t.Fatal("lista vazia deve dar aviso vazio")
	}
	a := avisoFatos([]string{"37%", "Stanford", "2019", "4,5", "Oxford"})
	if !strings.Contains(a, "“37%”") || !strings.Contains(a, "e mais 1") || !strings.Contains(a, "não aparecem") {
		t.Fatalf("aviso inesperado: %s", a)
	}
}
