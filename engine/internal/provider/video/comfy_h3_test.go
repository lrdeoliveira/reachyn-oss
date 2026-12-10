package video

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"testing"
)

// Receita do template com a chave turbo ligada: LoRA de 8 passos em força 1, res_multistep,
// canvas de 768 px, vídeo E som do mesmo latente.
func TestH3I2VGraph(t *testing.T) {
	g := h3I2VGraph("a dog runs", "9:16", "base.png", 77, 124)
	in := func(no string) map[string]any { return g[no].(map[string]any)["inputs"].(map[string]any) }
	if l := in("lora"); l["lora_name"] != h3I2VLoRA || l["strength_model"] != 1.0 || l["model"].([]any)[0] != "unet" {
		t.Errorf("LoRA turbo: %v", l)
	}
	if s := in("sigmas"); s["steps"] != 8 || s["model"].([]any)[0] != "lora" {
		t.Errorf("agendador: %v", s)
	}
	if in("sampler")["sampler_name"] != "res_multistep" || in("guider")["model"].([]any)[0] != "lora" {
		t.Error("amostragem fora do template")
	}
	i2v := in("i2v")
	if i2v["width"] != 768 || i2v["height"] != 1344 || i2v["length"] != 124 || i2v["prompt"] != "a dog runs" {
		t.Errorf("i2v: %v", i2v)
	}
	if i2v["first_frame"].([]any)[0] != "img" || in("img")["image"] != "base.png" {
		t.Error("imagem de partida fora do primeiro quadro")
	}
	if v := in("vid"); v["audio"].([]any)[0] != "adec" || v["fps"] != 24 {
		t.Error("vídeo sem som ou fora de 24 qps")
	}
	if in("noise")["noise_seed"] != int64(77) {
		t.Error("semente")
	}
}

func TestH3I2VSizeEFrames(t *testing.T) {
	for _, a := range []string{"16:9", "9:16", "1:1", "4:3", "3:4", "banana"} {
		w, h := h3I2VSize(a)
		if w%32 != 0 || h%32 != 0 || min(w, h) != 768 || w*h > 768*1344 {
			t.Errorf("%s → %d×%d fora do canvas nativo", a, w, h)
		}
	}
	for in, quer := range map[string]int{"5": 124, "": 124, "10": 243, "15": 362, "60": 362, "2": 124, "10s": 243} {
		got := h3I2VFrames(in)
		if got != quer || got%17 != 5 {
			t.Errorf("%q → %d quadros, queria %d", in, got, quer)
		}
	}
}

// Pelo ComfyPrevia, "h3-i2v" manda o grafo do H3 turbo (não o do Wan nem o do Pika).
func TestComfyPreviaMandaGrafoDoH3(t *testing.T) {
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
	_, _, _ = New("").WithComfy(srv.URL).ComfyPrevia(t.Context(), h3I2VModel, "a dog", "16:9", "10", srv.URL+"/img.png", 7)
	g, _ := pedido["prompt"].(map[string]any)
	lora, _ := g["lora"].(map[string]any)
	if lora == nil || lora["inputs"].(map[string]any)["lora_name"] != h3I2VLoRA {
		t.Fatalf("o pedido não levou o grafo do H3: %v", pedido)
	}
	if l := g["i2v"].(map[string]any)["inputs"].(map[string]any)["length"]; l != float64(243) {
		t.Errorf("10 s viraram %v quadros", l)
	}
}
