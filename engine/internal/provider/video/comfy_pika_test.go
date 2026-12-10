package video

import (
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// O grafo local segue a receita oficial: adaptador do Pika em força 1.0 sobre o H3, amostrador
// lcm, os 6 passos de sigma fixos, e vídeo E som decodificados do mesmo latente. Mexer em
// qualquer um desses "pra simplificar" devolve um clipe, só que não o do modelo.
func TestPikaFlexGraph(t *testing.T) {
	g := pikaFlexGraph("a dog runs", "9:16", "base.png", 77, 124)
	in := func(no string) map[string]any { return g[no].(map[string]any)["inputs"].(map[string]any) }
	if l := in("lora"); l["lora_name"] != pikaFlexLoRA || l["strength_model"] != 1.0 {
		t.Errorf("adaptador errado: %v", l)
	}
	if in("sampler")["sampler_name"] != "lcm" || in("sigmas")["sigmas"] != pikaFlexSigmas {
		t.Error("amostragem fora da receita de 6 passos")
	}
	if n := strings.Count(pikaFlexSigmas, ","); n != 6 {
		t.Errorf("sigmas com %d intervalos, queria 6", n)
	}
	i2v := in("i2v")
	if i2v["width"] != 480 || i2v["height"] != 832 || i2v["length"] != 124 {
		t.Errorf("tamanho/duração errados: %v×%v, %v quadros", i2v["width"], i2v["height"], i2v["length"])
	}
	if ff := i2v["first_frame"].([]any); ff[0] != "img" || in("img")["image"] != "base.png" {
		t.Error("imagem de partida não chegou ao primeiro quadro")
	}
	if p := i2v["prompt"].(string); !strings.Contains(p, "0.00-second mark") || !strings.HasSuffix(p, "a dog runs") {
		t.Errorf("prompt sem o cabeçalho de alinhamento: %q", p)
	}
	if in("guider")["model"].([]any)[0] != "lora" {
		t.Error("o amostrador não usa o modelo com o adaptador")
	}
	vid := in("vid")
	if vid["audio"].([]any)[0] != "adec" || vid["images"].([]any)[0] != "dec" {
		t.Error("vídeo final sem som ou sem imagem")
	}
	if in("noise")["noise_seed"] != int64(77) {
		t.Error("seed não chegou ao ruído")
	}
}

// Lados múltiplos de 32 (o modelo recusa o resto) e na orientação pedida.
func TestPikaFlexSize(t *testing.T) {
	for _, a := range []string{"16:9", "9:16", "1:1", "4:3", "3:4", "banana", ""} {
		w, h := pikaFlexSize(a)
		if w <= 0 || h <= 0 || w%32 != 0 || h%32 != 0 {
			t.Errorf("%q: %dx%d não é múltiplo de 32", a, w, h)
		}
	}
	if w, h := pikaFlexSize("9:16"); w >= h {
		t.Errorf("9:16 deveria ser retrato, veio %dx%d", w, h)
	}
	if w, h := pikaFlexSize("banana"); w <= h {
		t.Errorf("formato desconhecido deveria cair no paisagem, veio %dx%d", w, h)
	}
}

// Duração fixa em 5 s (124 quadros, na grade 17k+5): é o que cabe nos 20 min do job no GPU pequena.
// Se isto subir sem o catálogo e o limite do job acompanharem, o clipe morre por tempo.
func TestPikaFlexFrames(t *testing.T) {
	for _, in := range []string{"", "3", "5", "10", "15"} {
		if got := pikaFlexFrames(in); got != 124 || got%17 != 5 {
			t.Errorf("duração %q = %d quadros, queria 124", in, got)
		}
	}
}

// Pelo ComfyPrevia, o modelo "pika-h3-flex" manda o grafo do Pika (não o do Wan) e nenhuma
// chave de conta: é execução local.
func TestComfyPreviaMandaGrafoDoPika(t *testing.T) {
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
			// Sem prompt_id: a chamada termina aqui com erro, sem esperar a fila.
			w.WriteHeader(http.StatusBadRequest)
			_, _ = w.Write([]byte(`{"error":"teste"}`))
		}
	}))
	defer srv.Close()
	_, _, _ = New("").WithComfy(srv.URL).ComfyPrevia(t.Context(), pikaFlexModel, "a dog", "16:9", "5", srv.URL+"/img.png", 7)
	g, _ := pedido["prompt"].(map[string]any)
	if _, ok := g["lora"]; !ok {
		t.Fatalf("o pedido não levou o grafo do Pika: %v", pedido)
	}
	if _, tem := pedido["extra_data"]; tem {
		t.Error("pedido local levou dados de conta")
	}
}
