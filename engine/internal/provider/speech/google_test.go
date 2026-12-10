package speech

import (
	"context"
	"testing"
)

func TestGoogleSpeechDisabledSemChave(t *testing.T) {
	c := New("").WithGoogle("")
	if c.GoogleEnabled() {
		t.Fatalf("esperava GoogleEnabled falso sem chave")
	}
	if err := c.PingGoogle(context.Background()); err == nil {
		t.Fatalf("esperava erro no PingGoogle sem chave")
	}
	_, _, err := c.GoogleTTS(context.Background(), "gemini-2.5-flash", "teste", "Puck", "pt-BR", "neutro")
	if err == nil {
		t.Fatalf("esperava erro ao tentar sintetizar sem chave")
	}
}

func TestGoogleSpeechEnabledComChave(t *testing.T) {
	c := New("").WithGoogle("fake-key-12345")
	if !c.GoogleEnabled() {
		t.Fatalf("esperava GoogleEnabled verdadeiro com chave")
	}
}
