package music

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestKieMusicCriaConsultaEDevolveAPrimeiraFaixa(t *testing.T) {
	consultas := 0
	var pedido map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer chave" {
			t.Errorf("sem a chave: %q", r.Header.Get("Authorization"))
		}
		switch {
		case r.Method == http.MethodPost && r.URL.Path == "/createTask":
			raw, _ := io.ReadAll(r.Body)
			_ = json.Unmarshal(raw, &pedido)
			_, _ = w.Write([]byte(`{"code":200,"msg":"success","data":{"taskId":"t1"}}`))
		case r.Method == http.MethodGet && r.URL.Path == "/recordInfo" && r.URL.Query().Get("taskId") == "t1":
			consultas++
			if consultas == 1 {
				_, _ = w.Write([]byte(`{"code":200,"data":{"state":"generating"}}`))
				return
			}
			_, _ = w.Write([]byte(`{"code":200,"data":{"state":"success","resultJson":"{\"data\":[{\"audio_url\":\"https://x.test/a.mp3\"},{\"audio_url\":\"https://x.test/b.mp3\"}]}"}}`))
		default:
			t.Errorf("rota inesperada %s %s", r.Method, r.URL.Path)
		}
	}))
	defer srv.Close()

	c := New("", "").WithKie("chave")
	c.kieBase, c.kieIntervalo = srv.URL, 1
	got, err := c.KieMusic(context.Background(), "music-2.6-free", "violão calmo", "", true)
	if err != nil || got != "https://x.test/a.mp3" {
		t.Fatalf("got %q err %v", got, err)
	}
	in := pedido["input"].(map[string]any)
	if pedido["model"] != "ai-music-api/generate" || in["model"] != "V6_MINI" || in["instrumental"] != true || in["custom_mode"] != false {
		t.Fatalf("pedido errado: %v", pedido)
	}
	if _, tem := in["lyrics"]; tem {
		t.Fatal("instrumental não leva letra")
	}
}

func TestKieMusicFalhaSemCitarOProvedor(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/createTask" {
			_, _ = w.Write([]byte(`{"code":200,"data":{"taskId":"t2"}}`))
			return
		}
		_, _ = w.Write([]byte(`{"code":200,"data":{"state":"fail","failMsg":"conteúdo recusado"}}`))
	}))
	defer srv.Close()
	c := New("", "").WithKie("chave")
	c.kieBase, c.kieIntervalo = srv.URL, 1
	_, err := c.KieMusic(context.Background(), "V6", "x", "[Verse] la la", false)
	if err == nil || !strings.Contains(err.Error(), "conteúdo recusado") || strings.Contains(strings.ToLower(err.Error()), "kie") {
		t.Fatalf("erro errado: %v", err)
	}
	if New("", "").PelaKie() {
		t.Fatal("sem chave não devia ligar")
	}
}

// Letra do cliente vai no modo personalizado: no automático o serviço ignora `lyrics`.
func TestKieMusicComLetraUsaModoPersonalizado(t *testing.T) {
	var pedido map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/createTask" {
			_ = json.NewDecoder(r.Body).Decode(&pedido)
			_, _ = w.Write([]byte(`{"code":200,"data":{"taskId":"t3"}}`))
			return
		}
		_, _ = w.Write([]byte(`{"code":200,"data":{"state":"success","resultJson":"{\"data\":[{\"audio_url\":\"https://x.test/c.mp3\"}]}"}}`))
	}))
	defer srv.Close()
	c := New("", "").WithKie("chave")
	c.kieBase, c.kieIntervalo = srv.URL, 1
	letra := "[Verse]\nO mel que o tempo não leva"
	if _, err := c.KieMusic(context.Background(), "V6", "Pop brasileiro animado, voz feminina\nviolão e percussão", letra, false); err != nil {
		t.Fatal(err)
	}
	in := pedido["input"].(map[string]any)
	if in["custom_mode"] != true || in["lyrics"] != letra || in["instrumental"] != false {
		t.Fatalf("pedido com letra errado: %v", in)
	}
	if in["style"] != "Pop brasileiro animado, voz feminina\nviolão e percussão" || in["title"] != "Pop brasileiro animado, voz feminina" {
		t.Fatalf("style/title errados: %v", in)
	}
	if _, tem := in["prompt"]; tem {
		t.Fatal("no modo personalizado a descrição vai em style, não em prompt")
	}
}
