package image

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// ponteFalsa devolve um PNG mínimo e guarda o último pedido recebido.
func ponteFalsa(t *testing.T, visto *map[string]any) *httptest.Server {
	t.Helper()
	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_ = json.NewDecoder(r.Body).Decode(visto)
		_ = json.NewEncoder(w).Encode(map[string]any{
			"ok": true, "ext": "png", "b64": base64.StdEncoding.EncodeToString([]byte("\x89PNG\r\n\x1a\n")),
		})
	}))
}

// O teto de 1500 é do image-01. Com ele, o prompt das pranchas de personagem (~1700 runas) chegava
// ao H3 com ~815 e perdia o travamento de identidade: a ficha da Mel saiu com pessoas (2026-12-09).
func TestCliImageH3NaoCortaPromptDePrancha(t *testing.T) {
	var visto map[string]any
	srv := ponteFalsa(t, &visto)
	defer srv.Close()
	c := New("")
	c.WithCliBridge(srv.URL, "t")

	prompt := "The EXACT SAME character as in the reference image. " + strings.Repeat("honey-brown dachshund with pink collar, ", 45) + "FIM-DO-PROMPT"
	if _, _, err := c.CliImage(context.Background(), "mmx-h3-image", prompt, "3:4", "", []string{"https://x.test/base.jpg"}); err != nil {
		t.Fatal(err)
	}
	enviado, _ := visto["prompt"].(string)
	if !strings.Contains(enviado, "FIM-DO-PROMPT") {
		t.Fatalf("o H3 recebeu o prompt cortado (%d runas)", len([]rune(enviado)))
	}
	if refs, _ := visto["ref_urls"].([]any); len(refs) != 1 {
		t.Fatalf("a referência não foi enviada: %v", visto["ref_urls"])
	}
}

// O image-01 continua com o teto real dele.
func TestCliImageMmxMantemTetoDe1500(t *testing.T) {
	var visto map[string]any
	srv := ponteFalsa(t, &visto)
	defer srv.Close()
	c := New("")
	c.WithCliBridge(srv.URL, "t")

	if _, _, err := c.CliImage(context.Background(), "mmx", strings.Repeat("palavra ", 400), "1:1", "", nil); err != nil {
		t.Fatal(err)
	}
	if n := len([]rune(visto["prompt"].(string))); n > 1500 {
		t.Fatalf("prompt do image-01 passou do teto: %d", n)
	}
}
