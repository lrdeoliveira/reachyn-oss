package escuta

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestConferirMandaTokenELeResultado(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("X-Service-Token") != "tk" || r.URL.Path != "/conferir" {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		var in map[string]any
		_ = json.NewDecoder(r.Body).Decode(&in)
		_ = json.NewEncoder(w).Encode(Resultado{Ok: in["idioma"] == "pt-BR", Nota: 0.9, Ouvido: in["texto"].(string)})
	}))
	defer srv.Close()
	r, err := New(srv.URL, "tk").Conferir(context.Background(), "https://s3/x.mp3", "olá", "pt-BR")
	if err != nil || !r.Ok || r.Ouvido != "olá" {
		t.Fatalf("r=%+v err=%v", r, err)
	}
	if _, err := New(srv.URL, "errado").Conferir(context.Background(), "u", "t", "pt"); err == nil {
		t.Fatal("token errado devia falhar")
	}
}

func TestFromEnvDesligadoSemConfig(t *testing.T) {
	t.Setenv("ESCUTA_URL", "")
	t.Setenv("ESCUTA_TOKEN", "x")
	if FromEnv() != nil {
		t.Fatal("sem URL a conferência devia ficar desligada")
	}
}

func TestConferirAvisaOPrazoAoServico(t *testing.T) {
	var prazo float64
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		var in map[string]any
		_ = json.NewDecoder(r.Body).Decode(&in)
		prazo, _ = in["prazo_s"].(float64)
		_ = json.NewEncoder(w).Encode(Resultado{Ok: true})
	}))
	defer srv.Close()
	if _, err := New(srv.URL, "tk").Conferir(context.Background(), "u", "t", "pt"); err != nil {
		t.Fatal(err)
	}
	// O serviço tem de terminar antes de o cliente desistir.
	if prazo <= 0 || prazo >= Prazo.Seconds() {
		t.Fatalf("prazo_s=%v deveria ser menor que %v", prazo, Prazo.Seconds())
	}
}
