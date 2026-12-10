package video

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
)

// Contrato do Gemini Omni (Interactions API) conforme a doc oficial lida em 2026-12-10:
// POST /interactions síncrono, vídeo em base64 em steps[].content[] (type "video").
// Nenhum teste aqui chama a API de verdade: tudo passa por httptest.

const omniChaveTeste = "chave-de-teste-nao-real"

// fakeOmni — servidor falso: guarda o corpo e o header, responde com status e corpo dados.
func fakeOmni(t *testing.T, status int, resposta string, corpo *map[string]any, chamadas *atomic.Int32) *httptest.Server {
	t.Helper()
	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if chamadas != nil {
			chamadas.Add(1)
		}
		if r.Method != http.MethodPost || r.URL.Path != "/v1beta/interactions" {
			t.Errorf("omni: %s %s, queria POST /v1beta/interactions", r.Method, r.URL.Path)
		}
		if r.Header.Get("x-goog-api-key") != omniChaveTeste {
			t.Errorf("omni: header de auth ausente ou errado")
		}
		if strings.Contains(r.URL.RawQuery, "key=") {
			t.Errorf("omni: a chave não pode ir na URL")
		}
		if corpo != nil {
			_ = json.NewDecoder(r.Body).Decode(corpo)
		}
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(status)
		_, _ = w.Write([]byte(resposta))
	}))
}

func respostaOmniComVideo(video []byte) string {
	return `{"id":"v1_x","status":"completed","model":"gemini-omni-1.2-flash","object":"interaction","steps":[` +
		`{"type":"user_input","content":[{"type":"text","text":"..."}]},` +
		`{"type":"thought","content":[{"type":"thought","text":"..."}]},` +
		`{"type":"model_output","content":[{"type":"video","mime_type":"video/mp4","data":"` +
		base64.StdEncoding.EncodeToString(video) + `"}]}]}`
}

func clienteOmni(srvURL string) *Client {
	return New(omniChaveTeste).WithGoogleBase(srvURL + "/v1beta")
}

func TestOmniT2VSucessoMontaOCorpoDaDoc(t *testing.T) {
	var corpo map[string]any
	srv := fakeOmni(t, http.StatusOK, respostaOmniComVideo([]byte("mp4-falso")), &corpo, nil)
	defer srv.Close()

	data, ext, err := clienteOmni(srv.URL).OmniGoogle(context.Background(), "gemini-omni-1.2-flash", "uma raposa", "9:16", "", 5)
	if err != nil {
		t.Fatalf("erro inesperado: %v", err)
	}
	if string(data) != "mp4-falso" || ext != "mp4" {
		t.Fatalf("vídeo = %q/%q", data, ext)
	}
	if corpo["model"] != "gemini-omni-1.2-flash" || corpo["input"] != "uma raposa" {
		t.Fatalf("model/input errados: %v", corpo)
	}
	rf, _ := corpo["response_format"].(map[string]any)
	if rf["type"] != "video" || rf["aspect_ratio"] != "9:16" || rf["resolution"] != "720p" || rf["duration"] != "5s" {
		t.Fatalf("response_format errado: %v", rf)
	}
	if corpo["store"] != false || corpo["background"] != false {
		t.Fatalf("store/background deviam ser false: %v", corpo)
	}
}

func TestOmniI2VMandaImagemAntesDoTexto(t *testing.T) {
	png := []byte("\x89PNG\r\n\x1a\n" + strings.Repeat("\x00", 32))
	img := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		_, _ = w.Write(png)
	}))
	defer img.Close()
	var corpo map[string]any
	srv := fakeOmni(t, http.StatusOK, respostaOmniComVideo([]byte("v")), &corpo, nil)
	defer srv.Close()

	if _, _, err := clienteOmni(srv.URL).OmniGoogle(context.Background(), "", "anima", "16:9", img.URL, 10); err != nil {
		t.Fatalf("erro inesperado: %v", err)
	}
	in, ok := corpo["input"].([]any)
	if !ok || len(in) != 2 {
		t.Fatalf("input do i2v devia ser lista [imagem, texto]: %v", corpo["input"])
	}
	im := in[0].(map[string]any)
	tx := in[1].(map[string]any)
	if im["type"] != "image" || im["mime_type"] != "image/png" || im["data"] != base64.StdEncoding.EncodeToString(png) {
		t.Fatalf("parte de imagem errada: %v", im)
	}
	if tx["type"] != "text" || tx["text"] != "anima" {
		t.Fatalf("parte de texto errada: %v", tx)
	}
	if corpo["model"] != OmniModel {
		t.Fatalf("model vazio devia virar %s, veio %v", OmniModel, corpo["model"])
	}
	if rf := corpo["response_format"].(map[string]any); rf["aspect_ratio"] != "16:9" || rf["duration"] != "10s" {
		t.Fatalf("response_format errado: %v", rf)
	}
}

func TestOmniErroDaAPINaoVazaProvedor(t *testing.T) {
	srv := fakeOmni(t, http.StatusBadRequest,
		`{"error":{"code":400,"message":"gemini-omni duration must be <= 15s","status":"INVALID_ARGUMENT"}}`, nil, nil)
	defer srv.Close()

	_, _, err := clienteOmni(srv.URL).OmniGoogle(context.Background(), "", "x", "9:16", "", 5)
	if err == nil {
		t.Fatal("http 400 devia virar erro")
	}
	msg := strings.ToLower(err.Error())
	for _, proibido := range []string{"gemini", "google", "omni", omniChaveTeste} {
		if strings.Contains(msg, proibido) {
			t.Fatalf("erro cita %q: %v", proibido, err)
		}
	}
}

func TestOmniErroNoCorpoComStatus200(t *testing.T) {
	srv := fakeOmni(t, http.StatusOK, `{"status":"failed","error":{"code":500,"message":"interno"}}`, nil, nil)
	defer srv.Close()

	if _, _, err := clienteOmni(srv.URL).OmniGoogle(context.Background(), "", "x", "9:16", "", 5); err == nil {
		t.Fatal("erro no corpo devia virar erro")
	}
}

func TestOmniSemVideoNaResposta(t *testing.T) {
	// completed, mas só texto (ex.: pedido bloqueado pelo filtro de segurança).
	srv := fakeOmni(t, http.StatusOK,
		`{"status":"completed","steps":[{"type":"model_output","content":[{"type":"text","text":"não posso"}]}]}`, nil, nil)
	defer srv.Close()

	_, _, err := clienteOmni(srv.URL).OmniGoogle(context.Background(), "", "x", "9:16", "", 5)
	if err == nil || !strings.Contains(err.Error(), "não devolveu vídeo") {
		t.Fatalf("sem vídeo devia dar erro claro, veio %v", err)
	}
}

func TestOmniDuracaoForaDaFaixaNaoChamaAAPI(t *testing.T) {
	var chamadas atomic.Int32
	srv := fakeOmni(t, http.StatusOK, respostaOmniComVideo([]byte("v")), nil, &chamadas)
	defer srv.Close()

	for _, d := range []int{2, 16, -1} {
		if _, _, err := clienteOmni(srv.URL).OmniGoogle(context.Background(), "", "x", "9:16", "", d); err == nil {
			t.Fatalf("duração %d devia ser recusada", d)
		}
	}
	if chamadas.Load() != 0 {
		t.Fatalf("duração inválida não pode gastar chamada paga (%d chamadas)", chamadas.Load())
	}
}

func TestOmniDuracaoZeroUsaOPadrao(t *testing.T) {
	var corpo map[string]any
	srv := fakeOmni(t, http.StatusOK, respostaOmniComVideo([]byte("v")), &corpo, nil)
	defer srv.Close()

	if _, _, err := clienteOmni(srv.URL).OmniGoogle(context.Background(), "", "x", "", "", 0); err != nil {
		t.Fatal(err)
	}
	rf := corpo["response_format"].(map[string]any)
	if rf["duration"] != "8s" || rf["aspect_ratio"] != "9:16" {
		t.Fatalf("padrão errado: %v", rf)
	}
}

func TestOmniSemChaveNaoChamaAAPI(t *testing.T) {
	var chamadas atomic.Int32
	srv := fakeOmni(t, http.StatusOK, respostaOmniComVideo([]byte("v")), nil, &chamadas)
	defer srv.Close()

	if _, _, err := New("").WithGoogleBase(srv.URL+"/v1beta").OmniGoogle(context.Background(), "", "x", "9:16", "", 5); err == nil {
		t.Fatal("sem chave devia dar erro")
	}
	if chamadas.Load() != 0 {
		t.Fatal("sem chave não pode chamar a API")
	}
}

func TestOmniImagemDePartidaInvalidaNaoGera(t *testing.T) {
	img := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		_, _ = w.Write([]byte("<html>não é imagem</html>"))
	}))
	defer img.Close()
	var chamadas atomic.Int32
	srv := fakeOmni(t, http.StatusOK, respostaOmniComVideo([]byte("v")), nil, &chamadas)
	defer srv.Close()

	if _, _, err := clienteOmni(srv.URL).OmniGoogle(context.Background(), "", "x", "9:16", img.URL, 5); err == nil {
		t.Fatal("imagem inválida devia dar erro")
	}
	if chamadas.Load() != 0 {
		t.Fatal("i2v sem imagem válida não pode virar t2v pago")
	}
}

func TestIsOmniModelEAspecto(t *testing.T) {
	for m, want := range map[string]bool{"gemini-omni-1.2-flash": true, "vid-google-omni": true, "veo": false, "": false} {
		if IsOmniModel(m) != want {
			t.Fatalf("IsOmniModel(%q) != %v", m, want)
		}
	}
	for a, want := range map[string]string{"9:16": "9:16", "16:9": "16:9", "1:1": "9:16", "4:5": "9:16", "": "9:16", "21:9": "16:9"} {
		if got := omniAspecto(a); got != want {
			t.Fatalf("omniAspecto(%q) = %q, queria %q", a, got, want)
		}
	}
}
