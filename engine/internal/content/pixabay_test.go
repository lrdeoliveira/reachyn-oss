package content

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestSearchStockMedia_VideoEImagem(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		if r.URL.Path == "/videos/" {
			_, _ = w.Write([]byte(`{"hits":[{"id":42,"duration":12,"tags":"ocean, waves","videos":{"medium":{"url":"https://cdn.example/v.mp4","width":1280,"height":720,"thumbnail":"https://cdn.example/t.jpg"}}}]}`))
			return
		}
		_, _ = w.Write([]byte(`{"hits":[{"id":99,"webformatURL":"https://cdn.example/p.jpg","largeImageURL":"https://cdn.example/l.jpg","imageWidth":1920,"imageHeight":1080,"tags":"ocean"}]}`))
	}))
	defer srv.Close()

	orig := pixabayBaseURL
	pixabayBaseURL = srv.URL
	defer func() { pixabayBaseURL = orig }()
	t.Setenv("PIXABAY_API_KEY", "test-key")

	vids, err := SearchStockMedia(context.Background(), "ocean", "video", "", 6)
	if err != nil || len(vids) != 1 || vids[0].MediaURL != "https://cdn.example/v.mp4" {
		t.Fatalf("resultado vídeo inesperado: %+v err=%v", vids, err)
	}

	imgs, err := SearchStockMedia(context.Background(), "ocean", "image", "horizontal", 6)
	if err != nil || len(imgs) != 1 || imgs[0].MediaURL != "https://cdn.example/l.jpg" {
		t.Fatalf("resultado imagem inesperado: %+v err=%v", imgs, err)
	}
}

// A chave (key=) nunca pode aparecer no erro devolvido (o handler repassa err.Error() ao navegador).
func TestSearchStockMedia_ErroNaoVazaChave(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		hj, _ := w.(http.Hijacker)
		c, _, _ := hj.Hijack()
		_ = c.Close() // derruba a conexão
	}))
	defer srv.Close()
	orig := pixabayBaseURL
	pixabayBaseURL = srv.URL
	defer func() { pixabayBaseURL = orig }()
	t.Setenv("PIXABAY_API_KEY", "SEGREDO-123")

	_, err := SearchStockMedia(context.Background(), "ocean", "video", "", 6)
	if err == nil {
		t.Fatal("esperava erro")
	}
	if strings.Contains(err.Error(), "SEGREDO-123") || strings.Contains(err.Error(), "key=") || strings.Contains(err.Error(), srv.URL) {
		t.Fatalf("erro vaza a chave/URL: %v", err)
	}
}
