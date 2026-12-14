package content

import (
	"strings"
	"testing"
	"unicode/utf8"
)

// Rascunho 615 (2026-12-12): resumo de 4,3 mil caracteres. O modelo só lia os primeiros 2500
// bytes e os posts, anexados no fim, nunca chegavam. Garante que os posts sobrevivem ao corte.
func TestCombineRefAndTextsKeepsPostsWithLongSummary(t *testing.T) {
	summary := strings.Repeat("Ação e tendência de IA em 2027. ", 400) // ~13 mil bytes
	ref := combineRefAndTexts(summary, []string{"POST-LINKEDIN sobre agentes", "POST-INSTA"})
	if len(ref) > imgRefMax {
		t.Fatalf("referência passou do teto: %d > %d", len(ref), imgRefMax)
	}
	if got := clip(ref, imgRefMax); !strings.Contains(got, "POST-LINKEDIN") || !strings.Contains(got, "POST-INSTA") {
		t.Fatal("os posts não chegam ao modelo depois do corte")
	}
	if !utf8.ValidString(ref) {
		t.Fatal("corte deixou UTF-8 inválido")
	}
}

func TestClipRespectsRuneBoundary(t *testing.T) {
	s := "aç" // 'ç' ocupa 2 bytes: cortar em 2 cairia no meio dele
	if got := clip(s, 2); got != "a" {
		t.Fatalf("clip(%q, 2) = %q, want %q", s, got, "a")
	}
	if got := clip("abc", 10); got != "abc" {
		t.Fatalf("texto curto mudou: %q", got)
	}
}

func TestRerankAnchorPrefersMostAdherentPost(t *testing.T) {
	got := rerankAnchor("tendências de IA", "resumo longo", []string{"  ", "post mais aderente", "outro"})
	if !strings.Contains(got, "post mais aderente") || strings.Contains(got, "resumo longo") {
		t.Fatalf("âncora deveria ser o 1º post não vazio: %q", got)
	}
	if got := rerankAnchor("tema", "resumo", nil); !strings.Contains(got, "resumo") {
		t.Fatalf("sem posts a âncora deveria ser o resumo: %q", got)
	}
}
