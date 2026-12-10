package music

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestYue2GraphStructure(t *testing.T) {
	g := yue2Graph("lofi chill dark ambient", "[Instrumental]", 45, 12345)
	ckpt := g["1"].(map[string]any)["inputs"].(map[string]any)["ckpt_name"].(string)
	if !strings.Contains(ckpt, "yue2") {
		t.Fatalf("esperava checkpoint yue2, veio %q", ckpt)
	}
	gen := g["3"].(map[string]any)["inputs"].(map[string]any)
	if gen["max_duration"] != 45 {
		t.Fatalf("esperava max_duration=45, veio %v", gen["max_duration"])
	}
}

func TestGenerateLocalRequiresComfyURL(t *testing.T) {
	c := New("", "")
	_, _, err := c.GenerateLocal(context.Background(), "rock", "", 30, 1)
	if err == nil || !strings.Contains(err.Error(), "COMFY_URL") {
		t.Fatalf("esperava erro citando COMFY_URL, veio: %v", err)
	}
}

func TestGenerateLocalEndToEndMock(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case r.Method == http.MethodPost && r.URL.Path == "/prompt":
			_ = json.NewEncoder(w).Encode(map[string]any{"prompt_id": "yue-job-1"})
		case r.URL.Path == "/history/yue-job-1":
			_ = json.NewEncoder(w).Encode(map[string]any{
				"yue-job-1": map[string]any{
					"outputs": map[string]any{
						"8": map[string]any{
							"audio": []map[string]any{
								{"filename": "track.mp3", "subfolder": "", "type": "output"},
							},
						},
					},
				},
			})
		case r.URL.Path == "/view":
			_, _ = w.Write([]byte("ID3FAKE_MP3_BYTES"))
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()

	c := New("", "").WithComfy(srv.URL)
	data, mime, err := c.GenerateLocal(context.Background(), "cinematic", "", 30, 42)
	if err != nil {
		t.Fatalf("erro inesperado: %v", err)
	}
	if mime != "audio/mpeg" || !strings.HasPrefix(string(data), "ID3") {
		t.Fatalf("retorno inesperado: mime=%q data=%q", mime, string(data))
	}
}
