package content

import (
	"strings"
	"testing"
)

func TestNormalizeHooks(t *testing.T) {
	longa := strings.Repeat("a", 200)
	in := []Hook{
		{Kind: "Cena", Text: "  Em 1957, um bipe vindo do céu parou o mundo.  "},
		{Kind: "pergunta", Text: "\"Como um bipe de rádio virou o mapa do seu celular?\""},
		{Kind: "pergunta", Text: "Segunda pergunta, que deve ser ignorada."},
		{Kind: "choque", Text: longa},                                 // acima do teto: descartada
		{Kind: "inventado", Text: "Tipo fora da lista."},              // tipo desconhecido: descartado
		{Kind: "choque", Text: ""},                                    // vazia: descartada
		{Kind: "choque", Text: "um sinal de rádio assustou o mundo."}, // igual à abertura atual
	}
	got := normalizeHooks(in, "Um sinal de rádio assustou o mundo.", 100)

	if len(got) != 2 {
		t.Fatalf("esperava 2 ganchos, veio %d: %+v", len(got), got)
	}
	if got[0].Kind != "pergunta" || got[1].Kind != "cena" {
		t.Fatalf("ordem ou tipos errados: %+v", got)
	}
	if got[0].Text != "Como um bipe de rádio virou o mapa do seu celular?" {
		t.Fatalf("aspas não foram removidas: %q", got[0].Text)
	}
	if got[1].Text != "Em 1957, um bipe vindo do céu parou o mundo." {
		t.Fatalf("espaços não foram removidos: %q", got[1].Text)
	}
}

func TestNormalizeHooksFolgaDoTeto(t *testing.T) {
	// Teto 100 com folga de 15%: 115 caracteres passam, 116 não.
	passa := normalizeHooks([]Hook{{Kind: "cena", Text: strings.Repeat("é", 115)}}, "", 100)
	if len(passa) != 1 {
		t.Fatalf("115 caracteres deveriam passar com teto 100")
	}
	barra := normalizeHooks([]Hook{{Kind: "cena", Text: strings.Repeat("é", 116)}}, "", 100)
	if len(barra) != 0 {
		t.Fatalf("116 caracteres deveriam ser descartados com teto 100")
	}
}
