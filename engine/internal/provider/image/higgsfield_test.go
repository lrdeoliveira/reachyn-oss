package image

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

func TestHiggsfieldImagePonteAteAPI(t *testing.T) {
	var path string
	var corpo map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodPost {
			path = r.URL.Path
			_ = json.NewDecoder(r.Body).Decode(&corpo)
		}
		_, _ = w.Write([]byte(`{"status":"completed","request_id":"r","images":[{"url":"https://cdn/i.png"}]}`))
	}))
	defer srv.Close()
	c := New("").WithHiggsfield("a:b")
	c.higgsfield.WithBase(srv.URL)

	url, err := c.HiggsfieldImage(context.Background(), "higgsfield-ai/soul/v2/standard", "um gato", "1:1", "", nil)
	if err != nil || url != "https://cdn/i.png" || path != "/higgsfield-ai/soul/v2/standard" {
		t.Fatalf("t2i url=%q path=%q err=%v", url, path, err)
	}
	if !strings.Contains(corpo["prompt"].(string), "um gato") {
		t.Errorf("prompt: %v", corpo["prompt"])
	}
	if _, err = c.HiggsfieldImage(context.Background(), "alibaba/qwen-image-3", "edita", "1:1", "", []string{"https://x/a.png"}); err != nil || path != "/alibaba/qwen-image-3/edit" {
		t.Fatalf("i2i path=%q err=%v", path, err)
	}
}

func TestHiggsfieldImageErrosDeConfig(t *testing.T) {
	c := New("")
	if _, err := c.HiggsfieldImage(context.Background(), "alibaba/qwen-image-3", "x", "1:1", "", nil); err == nil {
		t.Fatal("sem chave deve falhar")
	}
	c.WithHiggsfield("a:b")
	if _, err := c.HiggsfieldImage(context.Background(), "bytedance/seedance-2.5", "x", "1:1", "", nil); gerr.KindOf(err) != gerr.Config {
		t.Errorf("modelo de vídeo na imagem: %v", err)
	}
	if _, err := c.HiggsfieldImage(context.Background(), "nada", "x", "1:1", "", nil); gerr.KindOf(err) != gerr.Config {
		t.Errorf("modelo desconhecido: %v", err)
	}
}
