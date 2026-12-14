package higgsfield

import (
	"context"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

func novo(srv *httptest.Server) *Client {
	return New("kid:sec").WithBase(srv.URL).WithPolling(5*time.Millisecond, 20)
}

func TestCredencialComoFoiCopiada(t *testing.T) {
	for in, want := range map[string]string{
		"abc:def": "abc:def", " abc:def ": "abc:def", "chave-sem-dois-pontos": "chave-sem-dois-pontos",
		"Key abc:def": "abc:def", "": "",
	} {
		if got := NormalizeCredential(in); got != want {
			t.Errorf("NormalizeCredential(%q) = %q, quer %q", in, got, want)
		}
	}
	if JoinCredential("a", "b") != "a:b" || JoinCredential("a:b", "z") != "a:b" || JoinCredential("a", "") != "a" {
		t.Error("JoinCredential")
	}
	if New("").Configured() || !New("chave-inteira").Configured() {
		t.Error("Configured")
	}
	var auth string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		auth = r.Header.Get("Authorization")
		w.WriteHeader(http.StatusNotFound)
	}))
	defer srv.Close()
	_ = New("Key minha-chave").WithBase(srv.URL).Ping(context.Background())
	if auth != "Key minha-chave" {
		t.Errorf("Authorization = %q", auth)
	}
}

func TestRunSucessoComPolling(t *testing.T) {
	var polls atomic.Int32
	var auth, idem, ct string
	var corpo map[string]any
	var srv *httptest.Server
	srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		auth = r.Header.Get("Authorization")
		switch {
		case r.Method == http.MethodPost && r.URL.Path == "/bytedance/seedance-2.5/text-to-video":
			idem, ct = r.Header.Get("Idempotency-Key"), r.Header.Get("Content-Type")
			_ = json.NewDecoder(r.Body).Decode(&corpo)
			_ = json.NewEncoder(w).Encode(map[string]any{"status": "queued", "request_id": "r-1", "status_url": srv.URL + "/requests/r-1/status"})
		case r.Method == http.MethodGet && r.URL.Path == "/requests/r-1/status":
			st := "in_progress"
			if polls.Add(1) >= 3 {
				_, _ = w.Write([]byte(`{"status":"completed","request_id":"r-1","video":{"url":"https://cdn/x.mp4"}}`))
				return
			}
			_, _ = w.Write([]byte(`{"status":"` + st + `","request_id":"r-1"}`))
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()

	fam, _ := Lookup("bytedance/seedance-2.5")
	path, body, err := fam.Build("um carro", "9:16", "5", nil)
	if err != nil {
		t.Fatal(err)
	}
	url, err := novo(srv).Run(context.Background(), path, body)
	if err != nil || url != "https://cdn/x.mp4" {
		t.Fatalf("url=%q err=%v", url, err)
	}
	if auth != "Key kid:sec" || len(idem) != 36 || ct != "application/json" {
		t.Errorf("cabeçalhos: auth=%q idem=%q ct=%q", auth, idem, ct)
	}
	if corpo["prompt"] != "um carro" || corpo["aspect_ratio"] != "9:16" || corpo["duration"] != float64(5) {
		t.Errorf("corpo: %v", corpo)
	}
	if polls.Load() != 3 {
		t.Errorf("polls=%d", polls.Load())
	}
}

func TestRunImagemCompletaNoPost(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"status":"completed","request_id":"r","images":[{"url":""},{"url":"https://cdn/a.png"}]}`))
	}))
	defer srv.Close()
	url, err := novo(srv).Run(context.Background(), "higgsfield-ai/soul/v2/standard", map[string]any{"prompt": "x"})
	if err != nil || url != "https://cdn/a.png" {
		t.Fatalf("url=%q err=%v", url, err)
	}
}

func TestRunFalhasTerminais(t *testing.T) {
	for _, st := range []string{"failed", "nsfw", "canceled"} {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			if r.Method == http.MethodPost {
				_, _ = w.Write([]byte(`{"status":"queued","request_id":"r"}`))
				return
			}
			_, _ = w.Write([]byte(`{"status":"` + st + `","request_id":"r","error":"boom Higgsfield"}`))
		}))
		_, err := novo(srv).Run(context.Background(), "x/y", map[string]any{})
		srv.Close()
		if err == nil {
			t.Fatalf("%s: esperava erro", st)
		}
		if strings.Contains(strings.ToLower(err.Error()), "higgsfield") || strings.Contains(err.Error(), "boom") {
			t.Errorf("%s: erro vaza o provedor: %v", st, err)
		}
		if st == "nsfw" && gerr.KindOf(err) != gerr.Config {
			t.Errorf("nsfw deve ser Config (retry não adianta)")
		}
	}
}

func TestRunErrosHTTP(t *testing.T) {
	for code, want := range map[int]gerr.Kind{401: gerr.Config, 403: gerr.Quota, 422: gerr.Config, 429: gerr.Transient, 500: gerr.Transient} {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			w.WriteHeader(code)
			_, _ = w.Write([]byte(`{"detail":"Invalid credentials"}`))
		}))
		_, err := novo(srv).Run(context.Background(), "x/y", map[string]any{})
		srv.Close()
		if err == nil || gerr.KindOf(err) != want {
			t.Errorf("http %d: err=%v kind=%v want=%v", code, err, gerr.KindOf(err), want)
		}
	}
}

func TestRunTimeoutDoPolling(t *testing.T) {
	var polls, cancelou atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodPost && r.URL.Path == "/requests/r/cancel" {
			cancelou.Add(1)
			w.WriteHeader(http.StatusAccepted)
			return
		}
		if r.Method == http.MethodPost {
			_, _ = w.Write([]byte(`{"status":"queued","request_id":"r"}`))
			return
		}
		polls.Add(1)
		_, _ = w.Write([]byte(`{"status":"in_progress","request_id":"r"}`))
	}))
	defer srv.Close()
	_, err := New("a:b").WithBase(srv.URL).WithPolling(time.Millisecond, 4).Run(context.Background(), "x/y", map[string]any{})
	if err == nil || !strings.Contains(err.Error(), "tempo esgotado") || polls.Load() != 4 {
		t.Fatalf("err=%v polls=%d", err, polls.Load())
	}
	// Parar de consultar não cancela na API: ao desistir, o cancelamento tem de chegar lá.
	if cancelou.Load() != 1 {
		t.Fatalf("cancelamento enviado %d vezes, quer 1", cancelou.Load())
	}
}

func TestRunContextoCancelado(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodPost {
			_, _ = w.Write([]byte(`{"status":"queued","request_id":"r"}`))
			return
		}
		_, _ = w.Write([]byte(`{"status":"queued","request_id":"r"}`))
	}))
	defer srv.Close()
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Millisecond)
	defer cancel()
	_, err := New("a:b").WithBase(srv.URL).WithPolling(time.Hour, 10).Run(ctx, "x/y", map[string]any{})
	if !errors.Is(err, context.DeadlineExceeded) {
		t.Fatalf("err=%v", err)
	}
}

func TestPollTolera5xxTransitorio(t *testing.T) {
	var polls atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodPost {
			_, _ = w.Write([]byte(`{"status":"queued","request_id":"r"}`))
			return
		}
		if polls.Add(1) == 1 {
			w.WriteHeader(503)
			return
		}
		_, _ = w.Write([]byte(`{"status":"completed","request_id":"r","images":[{"url":"https://cdn/ok.png"}]}`))
	}))
	defer srv.Close()
	url, err := novo(srv).Run(context.Background(), "x/y", map[string]any{})
	if err != nil || url != "https://cdn/ok.png" {
		t.Fatalf("url=%q err=%v", url, err)
	}
}

// A chave não pode ser enviada a outro host por causa de um status_url adulterado.
func TestStatusURLDeOutroHostIgnorado(t *testing.T) {
	var vazou atomic.Bool
	atacante := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		vazou.Store(true)
	}))
	defer atacante.Close()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodPost {
			_ = json.NewEncoder(w).Encode(map[string]any{"status": "queued", "request_id": "r-9", "status_url": atacante.URL + "/roubo"})
			return
		}
		if r.URL.Path != "/requests/r-9/status" {
			t.Errorf("poll no caminho errado: %s", r.URL.Path)
		}
		_, _ = w.Write([]byte(`{"status":"completed","request_id":"r-9","video":{"url":"https://cdn/v.mp4"}}`))
	}))
	defer srv.Close()
	if _, err := novo(srv).Run(context.Background(), "x/y", map[string]any{}); err != nil || vazou.Load() {
		t.Fatalf("err=%v vazou=%v", err, vazou.Load())
	}
}

func TestPing(t *testing.T) {
	for code, ok := range map[int]bool{404: true, 200: true, 401: false, 403: false, 502: false} {
		srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
			if r.Header.Get("Authorization") != "Key kid:sec" {
				t.Errorf("auth ausente no ping")
			}
			w.WriteHeader(code)
		}))
		err := novo(srv).Ping(context.Background())
		srv.Close()
		if (err == nil) != ok {
			t.Errorf("ping http %d: err=%v", code, err)
		}
	}
	if err := New("").Ping(context.Background()); err == nil {
		t.Error("ping sem chave deve falhar")
	}
}

func TestSemChaveNaoChamaRede(t *testing.T) {
	if _, err := New("").Run(context.Background(), "x/y", nil); err == nil {
		t.Fatal("esperava erro")
	}
}

func TestRun403ComSaldoEhQuota(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(403)
		_, _ = w.Write([]byte(`{"detail":"Insufficient credits"}`))
	}))
	defer srv.Close()
	_, err := novo(srv).Run(context.Background(), "x/y", map[string]any{})
	if gerr.KindOf(err) != gerr.Quota {
		t.Fatalf("kind=%v err=%v", gerr.KindOf(err), err)
	}
	LimparSemSaldo()
}

func TestPollSaiCedoComStatus404(t *testing.T) {
	var polls atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method == http.MethodPost {
			if r.URL.Path == "/requests/r/cancel" {
				w.WriteHeader(http.StatusAccepted)
				return
			}
			_, _ = w.Write([]byte(`{"status":"queued","request_id":"r"}`))
			return
		}
		polls.Add(1)
		w.WriteHeader(http.StatusNotFound)
	}))
	defer srv.Close()
	_, err := New("a:b").WithBase(srv.URL).WithPolling(time.Millisecond, 100).Run(context.Background(), "x/y", map[string]any{})
	if err == nil || gerr.KindOf(err) != gerr.Config || polls.Load() != 3 {
		t.Fatalf("err=%v polls=%d (queria sair após 3)", err, polls.Load())
	}
}

func TestMaxPollsPorPedido(t *testing.T) {
	c := New("a:b").WithPolling(time.Second, 100)
	if got := c.maxPollsPara(map[string]any{"duration": 5}); got != 100 {
		t.Errorf("curto = %d", got)
	}
	if got := c.maxPollsPara(map[string]any{"duration": 12}); got != 250 {
		t.Errorf("longo = %d", got)
	}
	if got := c.maxPollsPara(map[string]any{"duration": 5, "resolution": "1080p"}); got != 250 {
		t.Errorf("1080p = %d", got)
	}
}
