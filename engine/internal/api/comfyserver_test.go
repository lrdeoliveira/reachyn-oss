package api

import (
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestComfyServerSemControleConfigurado(t *testing.T) {
	t.Setenv("COMFY_CONTROL_URL", "")
	t.Setenv("COMFY_CONTROL_TOKEN", "")
	s := &Server{}

	rec := httptest.NewRecorder()
	s.comfyServerStatus(rec, httptest.NewRequest(http.MethodGet, "/v1/comfy/server", nil))
	var st map[string]any
	_ = json.Unmarshal(rec.Body.Bytes(), &st)
	if rec.Code != http.StatusOK || st["configured"] != false {
		t.Fatalf("status sem controle: code=%d body=%s", rec.Code, rec.Body)
	}

	req := httptest.NewRequest(http.MethodPost, "/v1/comfy/server/start", nil)
	req.SetPathValue("acao", "start")
	rec = httptest.NewRecorder()
	s.comfyServerAction(rec, req)
	if rec.Code != http.StatusServiceUnavailable {
		t.Fatalf("start sem controle: quer 503, veio %d", rec.Code)
	}
}

func TestComfyServerRepassaTokenEPlaca(t *testing.T) {
	var gotToken, gotPath string
	ctl := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotToken, gotPath = r.Header.Get("X-Control-Token"), r.URL.RequestURI()
		_, _ = w.Write([]byte(`{"service":"activating","ready":false,"gpu":"G4"}`))
	}))
	defer ctl.Close()
	t.Setenv("COMFY_CONTROL_URL", ctl.URL)
	t.Setenv("COMFY_CONTROL_TOKEN", "segredo-de-teste")
	s := &Server{}

	req := httptest.NewRequest(http.MethodPost, "/v1/comfy/server/start?gpu=g4", nil)
	req.SetPathValue("acao", "start")
	rec := httptest.NewRecorder()
	s.comfyServerAction(rec, req)
	if rec.Code != http.StatusOK {
		t.Fatalf("start: code=%d body=%s", rec.Code, rec.Body)
	}
	if gotToken != "segredo-de-teste" || gotPath != "/start?gpu=G4" {
		t.Fatalf("repasse errado: token=%q path=%q", gotToken, gotPath)
	}

	// Placa fora da lista não passa adiante.
	req = httptest.NewRequest(http.MethodPost, "/v1/comfy/server/start?gpu=x;rm", nil)
	req.SetPathValue("acao", "start")
	s.comfyServerAction(httptest.NewRecorder(), req)
	if gotPath != "/start" {
		t.Fatalf("placa inválida repassada: %q", gotPath)
	}

	// Ação fora de start/stop é recusada sem chamar o controle.
	gotPath = ""
	req = httptest.NewRequest(http.MethodPost, "/v1/comfy/server/reboot", nil)
	req.SetPathValue("acao", "reboot")
	rec = httptest.NewRecorder()
	s.comfyServerAction(rec, req)
	if rec.Code != http.StatusNotFound || gotPath != "" {
		t.Fatalf("ação desconhecida: code=%d path=%q", rec.Code, gotPath)
	}
}

func TestComfyServerControleForaDoAr(t *testing.T) {
	t.Setenv("COMFY_CONTROL_URL", "http://127.0.0.1:1")
	t.Setenv("COMFY_CONTROL_TOKEN", "x")
	rec := httptest.NewRecorder()
	(&Server{}).comfyServerStatus(rec, httptest.NewRequest(http.MethodGet, "/v1/comfy/server", nil))
	var st map[string]any
	_ = json.Unmarshal(rec.Body.Bytes(), &st)
	if st["configured"] != true || st["reachable"] != false {
		t.Fatalf("controle fora do ar: %s", rec.Body)
	}
}
