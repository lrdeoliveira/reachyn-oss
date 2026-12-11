package content

import (
	"strings"
	"testing"
)

func TestParseStyleSpecJSON_ComMarkdownECoresInvalidas(t *testing.T) {
	raw := "```json\n" + `{
		"nome": "Abismo Azul Editorial",
		"paleta": {"bg": "#0a192f", "primary": "azul", "accent": "#38bdf8", "text": "#ffffff"},
		"iluminacao_textura": "contraste alto com brilho subaquático",
		"tipografia": "sans bold caixa alta",
		"ritmo_corte": "cortes a cada 3 segundos",
		"camera": "push-in lento contínuo",
		"transicoes": "corte seco com sting",
		"sfx": "bolhas sutis e whoosh grave",
		"diretriz_imagem": "Deep ocean flat vector illustration with subtle bioluminescent rim light.",
		"diretriz_video": "Slow continuous push-in with gentle rising bubbles.",
		"nao_copiar": ["logotipo original", "narrador da referência"]
	}` + "\n```"

	spec, err := ParseStyleSpecJSON(raw)
	if err != nil {
		t.Fatalf("erro inesperado: %v", err)
	}
	if spec.Nome != "Abismo Azul Editorial" {
		t.Fatalf("nome inesperado: %q", spec.Nome)
	}
	if spec.Paleta.Bg != "#0A192F" {
		t.Fatalf("esperava bg #0A192F, obteve %q", spec.Paleta.Bg)
	}
	// Cor inválida cai no fallback seguro
	if spec.Paleta.Primary != "#1E293B" {
		t.Fatalf("esperava fallback #1E293B, obteve %q", spec.Paleta.Primary)
	}
	prompt := FormatStylePrompt(spec)
	if !strings.Contains(prompt, "#0A192F") || !strings.Contains(prompt, "bioluminescent") {
		t.Fatalf("FormatStylePrompt inesperado: %s", prompt)
	}
}

func TestExtractStyleFractions(t *testing.T) {
	if got := len(ExtractStyleFractions(1)); got != 8 {
		t.Fatalf("esperava 8 frações para 1 vídeo, obteve %d", got)
	}
	if got := len(ExtractStyleFractions(2)); got != 5 {
		t.Fatalf("esperava 5 frações por vídeo para 2 vídeos, obteve %d", got)
	}
	if got := len(ExtractStyleFractions(3)); got != 4 {
		t.Fatalf("esperava 4 frações por vídeo para 3 vídeos, obteve %d", got)
	}
}
