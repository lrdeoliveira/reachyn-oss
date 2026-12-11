package content

import (
	"strings"
	"testing"
)

// O guia do Instagram mandava "complementa o vídeo" e "o link está na bio" em todo post, com ou
// sem vídeo (geral de 2026-12-11).
func TestGuiaDoInstagramNaoPrometeVideoNemLink(t *testing.T) {
	g := strings.ToLower(platGuide["instagram"])
	for _, proibido := range []string{"vídeo", "link", "bio"} {
		if strings.Contains(g, proibido) {
			t.Fatalf("o guia do Instagram ainda cita %q: %s", proibido, platGuide["instagram"])
		}
	}
	if !strings.Contains(platGuide["linkedin"], "hashtags") {
		t.Fatal("o guia do LinkedIn tem de pedir hashtags")
	}
}
