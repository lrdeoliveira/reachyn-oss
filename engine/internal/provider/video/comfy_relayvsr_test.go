package video

import (
	"encoding/json"
	"io"
	"mime"
	"mime/multipart"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// Receita do template: 1 passo euler/simple, CFG 1, decodificação do próprio RelayVSR e o som +
// quadros por segundo do original remontados na saída.
func TestRelayVSRGraph(t *testing.T) {
	g := relayVSRGraph("in.mp4", 5)
	in := func(no string) map[string]any { return g[no].(map[string]any)["inputs"].(map[string]any) }
	if in("in")["file"] != "in.mp4" || in("unet")["unet_name"] != relayVSRUNET || in("vae")["vae_name"] != relayVSRVAE {
		t.Error("entrada/pesos fora do template")
	}
	if ks := in("ks"); ks["steps"] != 1 || ks["cfg"] != 1.0 || ks["latent_image"].([]any)[0] != "cnd" {
		t.Errorf("amostrador: %v", ks)
	}
	if d := in("dec"); d["images"].([]any)[0] != "comp" || d["samples"].([]any)[0] != "ks" {
		t.Errorf("decodificação: %v", d)
	}
	v := in("vid")
	if a := v["audio"].([]any); a[0] != "comp" || a[1] != 1 {
		t.Error("o som do original não volta")
	}
	if f := v["fps"].([]any); f[0] != "comp" || f[1] != 2 {
		t.Error("o fps do original não volta")
	}
}

// O vídeo é baixado do acervo, subido com extensão de vídeo e o grafo vai pro ComfyUI.
func TestComfyUpscaleVideoSobeOVideoEMandaOGrafo(t *testing.T) {
	var pedido map[string]any
	var subido string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/clip.mp4":
			_, _ = w.Write([]byte("mp4"))
		case "/upload/image":
			_, params, _ := mime.ParseMediaType(r.Header.Get("Content-Type"))
			mr := multipart.NewReader(r.Body, params["boundary"])
			for p, err := mr.NextPart(); err == nil; p, err = mr.NextPart() {
				if p.FormName() == "image" {
					subido = p.FileName()
				}
			}
			_, _ = w.Write([]byte(`{"name":"` + subido + `"}`))
		case "/prompt":
			b, _ := io.ReadAll(r.Body)
			_ = json.Unmarshal(b, &pedido)
			w.WriteHeader(http.StatusBadRequest)
			_, _ = w.Write([]byte(`{"error":"teste"}`))
		}
	}))
	defer srv.Close()
	_, _, err := New("").WithComfy(srv.URL).ComfyUpscaleVideo(t.Context(), RelayVSRModel, srv.URL+"/clip.mp4?x=1")
	if err == nil || !strings.Contains(err.Error(), "teste") {
		t.Fatalf("erro do ComfyUI deveria subir: %v", err)
	}
	if !strings.HasSuffix(subido, ".mp4") {
		t.Errorf("vídeo subido como %q", subido)
	}
	g, _ := pedido["prompt"].(map[string]any)
	if in, _ := g["in"].(map[string]any); in == nil || in["inputs"].(map[string]any)["file"] != subido {
		t.Fatalf("o grafo não lê o vídeo subido: %v", g)
	}
	if _, _, err := New("").WithComfy(srv.URL).ComfyUpscaleVideo(t.Context(), "outro", srv.URL+"/clip.mp4"); err == nil {
		t.Error("fluxo desconhecido deveria falhar")
	}
	if _, _, err := New("").WithComfy(srv.URL).ComfyUpscaleVideo(t.Context(), RelayVSRModel, " "); err == nil {
		t.Error("sem vídeo deveria falhar")
	}
}
