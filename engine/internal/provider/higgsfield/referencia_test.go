package higgsfield

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"reflect"
	"testing"
)

// reference-to-video do Seedance 2.5 (doc lida em 2026-12-11): listas na ordem, cortadas no teto,
// duração 4..30, resolução só do enum, aspecto mais próximo.
func TestBuildRefSeedance(t *testing.T) {
	fam, _ := Lookup("bytedance/seedance-2.5")
	path, b, err := fam.BuildRef(" follow video 1 exactly ", "9:16", "40", "720P",
		[]string{"https://m/ana.png", " ", "https://m/leo.png"}, []string{"https://m/previa.mp4"})
	if err != nil {
		t.Fatal(err)
	}
	if path != "bytedance/seedance-2.5/reference-to-video" {
		t.Errorf("path=%s", path)
	}
	want := map[string]any{
		"prompt": "follow video 1 exactly", "aspect_ratio": "9:16", "duration": 30, "resolution": "720p",
		"image_urls": []string{"https://m/ana.png", "https://m/leo.png"}, "video_urls": []string{"https://m/previa.mp4"},
	}
	if !reflect.DeepEqual(b, want) {
		t.Errorf("corpo=%v", b)
	}

	_, b, _ = fam.BuildRef("x", "4:5", "2", "4k", nil, []string{"https://m/v.mp4"})
	if b["duration"] != 4 || b["aspect_ratio"] != "3:4" {
		t.Errorf("faixa/aspecto: %v", b)
	}
	if _, ok := b["resolution"]; ok {
		t.Error("4k não existe no schema do 2.5: não pode ir no corpo (422)")
	}
	if _, ok := b["image_urls"]; ok {
		t.Error("lista vazia não vai no corpo (minItems 1)")
	}

	muitos := make([]string, 12)
	for i := range muitos {
		muitos[i] = "https://m/v.mp4"
	}
	_, b, _ = fam.BuildRef("x", "", "", "", nil, muitos)
	if len(b["video_urls"].([]string)) != 10 {
		t.Error("teto de 10 vídeos")
	}

	if _, _, err := fam.BuildRef("x", "", "", "", nil, nil); err == nil {
		t.Error("sem referência tem de falhar")
	}
	if _, _, err := fam.BuildRef(" ", "", "", "", nil, muitos); err == nil {
		t.Error("prompt vazio tem de falhar")
	}
	kling, _ := Lookup("kling-video/v3.0/pro")
	if _, _, err := kling.BuildRef("x", "", "", "", nil, muitos); err == nil {
		t.Error("modelo sem reference-to-video tem de recusar, nunca cair em outro workflow")
	}
}

func TestRunReferencia(t *testing.T) {
	var corpo map[string]any
	var srv *httptest.Server
	srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch {
		case r.Method == http.MethodPost && r.URL.Path == "/bytedance/seedance-2.5/reference-to-video":
			_ = json.NewDecoder(r.Body).Decode(&corpo)
			_ = json.NewEncoder(w).Encode(map[string]any{"status": "queued", "request_id": "r-9", "status_url": srv.URL + "/requests/r-9/status"})
		case r.URL.Path == "/requests/r-9/status":
			_, _ = w.Write([]byte(`{"status":"completed","request_id":"r-9","video":{"url":"https://cdn/ref.mp4"}}`))
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()
	fam, _ := Lookup("bytedance/seedance-2.5")
	path, body, _ := fam.BuildRef("p", "16:9", "5", "480p", []string{"https://m/a.png"}, []string{"https://m/v.mp4"})
	url, err := novo(srv).Run(context.Background(), path, body)
	if err != nil || url != "https://cdn/ref.mp4" {
		t.Fatalf("url=%q err=%v", url, err)
	}
	if corpo["video_urls"].([]any)[0] != "https://m/v.mp4" || corpo["resolution"] != "480p" {
		t.Errorf("corpo enviado: %v", corpo)
	}
}
