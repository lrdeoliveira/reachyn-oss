package content

import (
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"sync/atomic"
	"testing"

	"github.com/redfoxcode/reachyn/engine/internal/media"
	"github.com/redfoxcode/reachyn/engine/internal/provider/video"
)

// Roteamento do provider "google" depois que o Veo 3.1 preview saiu do ar (22/10/2026): o clipe
// vai pro Gemini Omni (síncrono, bytes), sobe pelo /persist-bytes e NÃO é retentado (cada
// chamada aceita é cobrada por segundo de vídeo).

func omniFake(t *testing.T, ok bool, corpo *map[string]any, chamadas *atomic.Int32) *httptest.Server {
	t.Helper()
	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		chamadas.Add(1)
		if r.URL.Path != "/v1beta/interactions" {
			t.Errorf("omni: caminho %s", r.URL.Path)
		}
		if corpo != nil {
			_ = json.NewDecoder(r.Body).Decode(corpo)
		}
		w.Header().Set("Content-Type", "application/json")
		if !ok {
			w.WriteHeader(http.StatusInternalServerError)
			_, _ = w.Write([]byte(`{"error":{"code":500,"message":"falhou"}}`))
			return
		}
		_, _ = w.Write([]byte(`{"status":"completed","steps":[{"type":"model_output","content":[{"type":"video","mime_type":"video/mp4","data":"` +
			base64.StdEncoding.EncodeToString([]byte("mp4")) + `"}]}]}`))
	}))
}

func TestClipGoogleVaiProOmniEPersisteBytes(t *testing.T) {
	var chamadas atomic.Int32
	var pedido, persistido map[string]any
	g := omniFake(t, true, &pedido, &chamadas)
	defer g.Close()
	ff := persistFake(t, &persistido)
	defer ff.Close()

	s := New(nil, nil, nil, nil, nil,
		video.New("chave-falsa").WithGoogleBase(g.URL+"/v1beta"),
		nil, nil, media.New(ff.URL, "tok"), nil, nil)

	url, err := s.clipModelOrdered(t.Context(), "google", video.OmniModel, "", nil, "uma raposa", "10", "9:16", video.MagnificVideoSpec{}, video.KieVideoSpec{})
	if err != nil {
		t.Fatalf("omni deveria gerar: %v", err)
	}
	if url != "https://s3.exemplo/midia.mp4" {
		t.Fatalf("url = %q", url)
	}
	rf, _ := pedido["response_format"].(map[string]any)
	if rf["duration"] != "10s" {
		t.Errorf("a duração da cena tem que viajar: %v", rf)
	}
	if persistido["kind"] != "clip" || persistido["ext"] != "mp4" {
		t.Errorf("persist-bytes recebeu %v", persistido)
	}
}

func TestClipGoogleOmniNaoRetenta(t *testing.T) {
	var chamadas atomic.Int32
	g := omniFake(t, false, nil, &chamadas)
	defer g.Close()

	s := New(nil, nil, nil, nil, nil,
		video.New("chave-falsa").WithGoogleBase(g.URL+"/v1beta"),
		nil, nil, media.New("http://127.0.0.1:1", "tok"), nil, nil)

	if _, err := s.clipModelOrdered(t.Context(), "google", video.OmniModel, "", []string{}, "x", "5", "9:16", video.MagnificVideoSpec{}, video.KieVideoSpec{}); err == nil {
		t.Fatal("erro da API devia subir")
	}
	if chamadas.Load() != 1 {
		t.Fatalf("chamadas = %d, queria 1 (sem retry em geração paga)", chamadas.Load())
	}
}

func TestIsVeoLegado(t *testing.T) {
	for m, want := range map[string]bool{"veo": true, "veo-3.1-fast-generate-preview": true, "gemini-omni-1.2-flash": false, "": false} {
		if isVeoLegado(m) != want {
			t.Fatalf("isVeoLegado(%q) != %v", m, want)
		}
	}
}
