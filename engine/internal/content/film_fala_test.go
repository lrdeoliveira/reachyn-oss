package content

import "testing"

// A narração do filme chega por cena (`Scripts`), com `Script` vazio. A guarda antiga só olhava
// `Script` e recusava toda montagem com narração (2026-12-11).
func TestTemFala(t *testing.T) {
	if temFala(nil) || temFala([]string{"", "  "}) {
		t.Fatal("lista vazia ou só de brancos não é fala")
	}
	if !temFala([]string{"", "Uma fala."}) {
		t.Fatal("uma cena com fala basta")
	}
}
