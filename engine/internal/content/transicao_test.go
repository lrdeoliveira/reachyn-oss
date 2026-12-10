package content

import (
	"strings"
	"testing"
)

func TestLimparTransicao(t *testing.T) {
	casos := []struct {
		nome, entrada, quer string
	}{
		{
			"texto limpo passa inteiro",
			"The camera pushes in slowly past the desk. It then orbits left to reveal the window.",
			"The camera pushes in slowly past the desk. It then orbits left to reveal the window.",
		},
		{
			"aspas e marcação saem",
			"\"**The camera** tracks right along the wall.\nIt rises over the rooftops.\"",
			"The camera tracks right along the wall. It rises over the rooftops.",
		},
		{
			"frase com efeito de edição é descartada",
			"The camera pulls back from the face. The scene fades to the city. It keeps craning up over the street.",
			"The camera pulls back from the face. It keeps craning up over the street.",
		},
		{
			"menção aos quadros é descartada",
			"Starting from image 1, the camera moves. The camera tilts down toward the table.",
			"The camera tilts down toward the table.",
		},
		{
			"número decimal não quebra a frase",
			"The camera pushes in at 1.5x speed toward the door.",
			"The camera pushes in at 1.5x speed toward the door.",
		},
		{"vazio devolve vazio", "   ", ""},
		{"só efeito de edição devolve vazio", "Dissolve into the next scene.", ""},
	}
	for _, c := range casos {
		if got := limparTransicao(c.entrada); got != c.quer {
			t.Errorf("%s:\n  veio: %q\n  quer: %q", c.nome, got, c.quer)
		}
	}
}

func TestLimparTransicaoRespeitaTetoEQuatroFrases(t *testing.T) {
	cinco := strings.Repeat("The camera drifts forward along the corridor. ", 5)
	if n := len(dividirFrases(limparTransicao(cinco))); n != 4 {
		t.Errorf("quer 4 frases, veio %d", n)
	}

	longa := strings.Repeat("The camera glides over a very long stretch of empty road under a wide sky. ", 20)
	got := limparTransicao(longa)
	if len(got) > transicaoMax {
		t.Errorf("passou do teto: %d", len(got))
	}
	if !strings.HasSuffix(got, ".") {
		t.Errorf("deve terminar em fim de frase: %q", got)
	}
}
