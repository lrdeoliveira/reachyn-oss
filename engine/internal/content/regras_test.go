package content

import (
	"context"
	"strings"
	"testing"
)

func TestBlocoDeRegras(t *testing.T) {
	if blocoDeRegras(context.Background()) != "" {
		t.Fatal("sem regras o prompt não pode mudar")
	}
	if blocoDeRegras(ComRegras(context.Background(), "   ")) != "" {
		t.Fatal("regra em branco não pode virar bloco")
	}
	b := blocoDeRegras(ComRegras(context.Background(), "- termine com uma pergunta"))
	if !strings.Contains(b, "termine com uma pergunta") || !strings.Contains(b, "<<<USER_INPUT>>>") {
		t.Fatalf("bloco sem a regra ou sem delimitação: %q", b)
	}
	longo := blocoDeRegras(ComRegras(context.Background(), strings.Repeat("a", 5000)))
	if strings.Count(longo, "a") > maxRegras+200 {
		t.Fatal("regras sem teto")
	}
}
