package video

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func ltxIn(g map[string]any, no string) map[string]any {
	return g[no].(map[string]any)["inputs"].(map[string]any)
}

// Receita do template: estágio 1 na metade da resolução com a imagem em força 0.7, upscale 2×
// no latente, estágio 2 com a imagem em força 1.0, vídeo E som do mesmo latente, sem o ramo de
// expansão de prompt (nada de gemma4_e2b nem TextGenerateLTX2Prompt).
func TestLTX25Graph(t *testing.T) {
	g := ltx25Graph("a dog runs", "9:16", "base.png", 77, 121)
	if l := ltxIn(g, "lat1"); l["width"] != 368 || l["height"] != 640 || l["length"] != 121 {
		t.Errorf("estágio 1: %v", l)
	}
	if ltxIn(g, "i2v1")["strength"] != 0.7 || ltxIn(g, "i2v2")["strength"] != 1.0 {
		t.Error("forças da imagem fora do template")
	}
	if ltxIn(g, "ups")["samples"].([]any)[0] != "sep1" || ltxIn(g, "i2v2")["latent"].([]any)[0] != "ups" {
		t.Error("o 2º estágio não parte do latente ampliado")
	}
	if a := ltxIn(g, "av2")["audio_latent"].([]any); a[0] != "sep1" || a[1] != 1 {
		t.Error("o som do 1º estágio não segue pro 2º")
	}
	if ltxIn(g, "noise1")["noise_seed"] != int64(77) || ltxIn(g, "noise2")["noise_seed"] != 42 {
		t.Error("sementes fora do template")
	}
	if ltxIn(g, "sig1")["sigmas"] != ltx25Sigmas1 || ltxIn(g, "sig2")["sigmas"] != ltx25Sigmas2 {
		t.Error("sigmas fora do template")
	}
	if ltxIn(g, "pos")["text"] != "a dog runs" || ltxIn(g, "img")["image"] != "base.png" {
		t.Error("prompt/imagem não chegaram ao grafo")
	}
	if v := ltxIn(g, "vid"); v["audio"].([]any)[0] != "adec" || v["fps"] != 24.0 {
		t.Error("vídeo sem som ou fora de 24 qps")
	}
	if ltxIn(g, "rsz")["resize_type.longer_size"] != 1536 {
		t.Error("redimensionamento da imagem de partida fora do template")
	}
	for id, v := range g {
		no := v.(map[string]any)
		if no["class_type"] == "TextGenerateLTX2Prompt" {
			t.Errorf("nó %s: o ramo de expansão deveria estar desligado", id)
		}
		if n, _ := no["inputs"].(map[string]any)["clip_name"].(string); strings.Contains(n, "e2b") {
			t.Errorf("nó %s carrega o gemma4_e2b", id)
		}
	}
}

func TestLTX25SizeEFrames(t *testing.T) {
	for a, quer := range map[string][2]int{"16:9": {1280, 736}, "9:16": {736, 1280}, "1:1": {960, 960}, "banana": {1280, 736}} {
		w, h := ltx25Size(a)
		if w != quer[0] || h != quer[1] || w%32 != 0 || h%32 != 0 {
			t.Errorf("%s → %d×%d, queria %v", a, w, h, quer)
		}
	}
	for in, quer := range map[string]int{"5": 121, "": 121, "10": 241, "10s": 241, "60": 241, "1": 73} {
		got := ltx25Frames(in)
		if got != quer || (got-1)%8 != 0 {
			t.Errorf("%q → %d quadros, queria %d (8n+1)", in, got, quer)
		}
	}
}

// Pelo ComfyPrevia, "ltx25-i2v" manda o grafo do LTX-2.5.
func TestComfyPreviaMandaGrafoDoLTX25(t *testing.T) {
	var pedido map[string]any
	var srv *httptest.Server
	srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/img.png":
			_, _ = w.Write([]byte("png"))
		case "/upload/image":
			_, _ = w.Write([]byte(`{"name":"base.png"}`))
		case "/prompt":
			b, _ := io.ReadAll(r.Body)
			_ = json.Unmarshal(b, &pedido)
			w.WriteHeader(http.StatusBadRequest)
			_, _ = w.Write([]byte(`{"error":"teste"}`))
		}
	}))
	defer srv.Close()
	_, _, _ = New("").WithComfy(srv.URL).ComfyPrevia(t.Context(), ltx25Model, "a dog", "16:9", "10", srv.URL+"/img.png", 7)
	g, _ := pedido["prompt"].(map[string]any)
	up, _ := g["up"].(map[string]any)
	if up == nil || up["inputs"].(map[string]any)["model_name"] != ltx25Upscaler {
		t.Fatalf("o pedido não levou o grafo do LTX-2.5: %v", pedido)
	}
	if l := g["lat1"].(map[string]any)["inputs"].(map[string]any)["length"]; l != float64(241) {
		t.Errorf("10 s viraram %v quadros", l)
	}
}
