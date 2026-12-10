package content

import (
	"context"
	"testing"
)

// O modelo de texto escolhido na tela viaja pelo contexto; sem escolha, vale o padrão.
func TestLinhaDeTextoDoContexto(t *testing.T) {
	padrao := linhaDeTexto(context.Background())
	if padrao.Primary != "cli-bridge" || padrao.Model != "" {
		t.Fatalf("padrão inesperado: %+v", padrao)
	}
	ctx := ComLinhaDeTexto(context.Background(), GenLine{Primary: "cli-bridge", Model: "claude"})
	got := linhaDeTexto(ctx)
	if got.Model != "claude" || got.Primary != "cli-bridge" || got.Fallback == "" {
		t.Fatalf("linha do contexto não respeitada: %+v", got)
	}
	if ComLinhaDeTexto(context.Background(), GenLine{}) != context.Background() {
		t.Fatal("linha vazia não pode alterar o contexto")
	}
}

// Todo adapter de texto ligado no catálogo precisa passar pela allowlist; fora dela vira "".
func TestCliTextAdapterAllowlist(t *testing.T) {
	for _, m := range []string{"codex", "agy", "claude", "grok", "cursor"} {
		if cliTextAdapter(m) != m {
			t.Errorf("%s deveria passar", m)
		}
	}
	if cliTextAdapter("grok@gemini-4-neon") != "grok@gemini-4-neon" || cliTextAdapter("grok@--x y") != "" {
		t.Error("grok@<modelo> válido passa; malformado não")
	}
	if cliTextAdapter("claude-fable-5") != "" {
		t.Error("id de agregador não pode passar cru")
	}
}
