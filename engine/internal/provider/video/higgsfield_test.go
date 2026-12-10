package video

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

func TestHiggsfieldVideoDesligadoEModeloInvalido(t *testing.T) {
	c := New("")
	if c.HasHiggsfield() {
		t.Fatal("sem credencial deve estar desligado")
	}
	if _, err := c.HiggsfieldVideo(context.Background(), "kling-video/v3.0/pro", "x", "16:9", "5", nil); err == nil {
		t.Fatal("esperava erro sem chave")
	}
	c.WithHiggsfield("a:b")
	if !c.HasHiggsfield() {
		t.Fatal("credencial completa deve ligar")
	}
	// imagem não é modelo de vídeo
	if _, err := c.HiggsfieldVideo(context.Background(), "alibaba/qwen-image-3", "x", "16:9", "5", nil); gerr.KindOf(err) != gerr.Config {
		t.Errorf("modelo de imagem no vídeo: %v", err)
	}
}

func TestHiggsfieldVideoPonteAteAPI(t *testing.T) {
	var path string
	var corpo map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodPost {
			path = r.URL.Path
			_ = json.NewDecoder(r.Body).Decode(&corpo)
		}
		_, _ = w.Write([]byte(`{"status":"completed","request_id":"r","video":{"url":"https://cdn/v.mp4"}}`))
	}))
	defer srv.Close()
	c := New("").WithHiggsfield("a:b")
	c.higgsfield.WithBase(srv.URL)
	url, err := c.HiggsfieldVideo(context.Background(), "kling-video/v3.0/pro", "mova", "9:16", "5", []string{"https://x/f.png"})
	if err != nil || url != "https://cdn/v.mp4" {
		t.Fatalf("url=%q err=%v", url, err)
	}
	if path != "/kling-video/v3.0/pro/image-to-video" || corpo["image_url"] != "https://x/f.png" {
		t.Errorf("path=%q corpo=%v", path, corpo)
	}
}
