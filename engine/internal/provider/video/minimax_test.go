package video

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

type mmxCall struct {
	Method, Path string
	Body         map[string]any
}

// mmxServer — falsa API MiniMax: `route` decide a resposta por (método, path); registra os pedidos.
func mmxServer(t *testing.T, route func(r *http.Request, n int) (int, string)) (*MinimaxVideoClient, *[]mmxCall) {
	t.Helper()
	var calls []mmxCall
	var n int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		b, _ := io.ReadAll(r.Body)
		var body map[string]any
		_ = json.Unmarshal(b, &body)
		calls = append(calls, mmxCall{r.Method, r.URL.RequestURI(), body})
		if r.Header.Get("Authorization") != "Bearer k" {
			w.WriteHeader(401)
			return
		}
		st, resp := route(r, int(atomic.AddInt32(&n, 1)))
		w.Header().Set("Content-Type", "application/json")
		w.WriteHeader(st)
		_, _ = io.WriteString(w, resp)
	}))
	t.Cleanup(srv.Close)
	c := NewMinimaxVideo("k", srv.URL)
	c.pollEvery = time.Millisecond
	return c, &calls
}

// ── Hailuo (caminho legado /v1, o do vid-simples) ─────────────────────────────────────────────

func TestHailuoVideoFluxoCompleto(t *testing.T) {
	c, calls := mmxServer(t, func(r *http.Request, n int) (int, string) {
		switch {
		case r.Method == "POST" && r.URL.Path == "/v1/video_generation":
			return 200, `{"task_id":"T1","base_resp":{"status_code":0,"status_msg":"success"}}`
		case r.URL.Path == "/v1/query/video_generation":
			if n < 3 {
				return 200, `{"status":"Processing"}`
			}
			return 200, `{"status":"Success","file_id":"F9"}`
		case r.URL.Path == "/v1/files/retrieve":
			return 200, `{"file":{"download_url":"https://cdn.exemplo/v.mp4"}}`
		}
		return 404, `{}`
	})
	url, err := c.HailuoVideo(context.Background(), "", "uma raposa corre", "5", "", "https://s3.exemplo/f.png", "")
	if err != nil || url != "https://cdn.exemplo/v.mp4" {
		t.Fatalf("url=%q err=%v", url, err)
	}
	b := (*calls)[0].Body
	if b["model"] != "MiniMax-Hailuo-2.3" || b["duration"] != float64(6) || b["resolution"] != "768P" || b["first_frame_image"] != "https://s3.exemplo/f.png" {
		t.Fatalf("corpo do submit inesperado: %v", b)
	}
	if (*calls)[1].Path != "/v1/query/video_generation?task_id=T1" || !strings.HasPrefix((*calls)[len(*calls)-1].Path, "/v1/files/retrieve?file_id=F9") {
		t.Fatalf("sequência de chamadas inesperada: %v", *calls)
	}
}

func TestHailuoVideoDuracaoClampaPara6ou10(t *testing.T) {
	c, calls := mmxServer(t, func(r *http.Request, n int) (int, string) {
		return 200, `{"task_id":"","base_resp":{"status_code":1,"status_msg":"x"}}`
	})
	_, _ = c.HailuoVideo(context.Background(), "", "p", "8", "", "", "")
	if (*calls)[0].Body["duration"] != float64(10) {
		t.Fatalf("8s deveria virar 10: %v", (*calls)[0].Body)
	}
}

func TestHailuoVideoCotaVemComo200ComBaseResp(t *testing.T) {
	c, _ := mmxServer(t, func(r *http.Request, n int) (int, string) {
		return 200, `{"base_resp":{"status_code":2056,"status_msg":"Token Plan usage limit reached"}}`
	})
	_, err := c.HailuoVideo(context.Background(), "", "p", "6", "", "", "")
	if gerr.KindOf(err) != gerr.Quota {
		t.Fatalf("200+2056 deveria ser Quota: %v", err)
	}
}

func TestHailuoVideoFalhaNoPoll(t *testing.T) {
	c, _ := mmxServer(t, func(r *http.Request, n int) (int, string) {
		if r.Method == "POST" {
			return 200, `{"task_id":"T","base_resp":{"status_code":0}}`
		}
		return 200, `{"status":"Fail"}`
	})
	if _, err := c.HailuoVideo(context.Background(), "", "p", "6", "", "", ""); err == nil {
		t.Fatal("esperava erro")
	}
}

// ── H3 (API v2) ────────────────────────────────────────────────────────────────────────────────

func TestH3VideoT2VFluxoCompleto(t *testing.T) {
	c, calls := mmxServer(t, func(r *http.Request, n int) (int, string) {
		if r.Method == "POST" {
			return 200, `{"task_id":"424"}`
		}
		if n < 3 {
			return 200, `{"task":{"id":"424","status":"running"}}`
		}
		return 200, `{"task":{"id":"424","status":"succeeded","content":{"url":"https://cdn.exemplo/h3.mp4"},"resolution":"768P","duration":5}}`
	})
	url, err := c.H3Video(context.Background(), "MiniMax-H3", "barco no lago", "5", "9:16", "", "", "")
	if err != nil || url != "https://cdn.exemplo/h3.mp4" {
		t.Fatalf("url=%q err=%v", url, err)
	}
	first := (*calls)[0]
	if first.Path != "/v2/video_generation" {
		t.Fatalf("path=%q", first.Path)
	}
	b := first.Body
	if b["model"] != "MiniMax-H3" || b["resolution"] != "768P" || b["duration"] != float64(5) || b["ratio"] != "9:16" || b["generate_audio"] != false {
		t.Fatalf("corpo inesperado: %v", b)
	}
	content := b["content"].([]any)
	if len(content) != 1 || content[0].(map[string]any)["type"] != "text" || content[0].(map[string]any)["text"] != "barco no lago" {
		t.Fatalf("content=%v", content)
	}
	if (*calls)[1].Path != "/v2/query/video_generation/424" {
		t.Fatalf("consulta em %q", (*calls)[1].Path)
	}
}

func TestH3VideoI2VUsaFirstFrameEAdaptive(t *testing.T) {
	c, calls := mmxServer(t, func(r *http.Request, n int) (int, string) {
		if r.Method == "POST" {
			return 200, `{"task_id":"1"}`
		}
		return 200, `{"id":"1","status":"succeeded","content":{"url":"https://cdn.exemplo/flat.mp4"}}` // formato flat
	})
	url, err := c.H3Video(context.Background(), "MiniMax-H3", "p", "5", "16:9", "", "https://s3.exemplo/f.png", "")
	if err != nil || url != "https://cdn.exemplo/flat.mp4" {
		t.Fatalf("url=%q err=%v", url, err)
	}
	b := (*calls)[0].Body
	if b["ratio"] != "adaptive" {
		t.Fatalf("i2v deve ir adaptive: %v", b["ratio"])
	}
	content := b["content"].([]any)
	img := content[1].(map[string]any)
	if img["type"] != "image_url" || img["role"] != "first_frame" || img["image_url"].(map[string]any)["url"] != "https://s3.exemplo/f.png" {
		t.Fatalf("content[1]=%v", img)
	}
}

func TestH3VideoLimitesPorModelo(t *testing.T) {
	c, calls := mmxServer(t, func(r *http.Request, n int) (int, string) {
		return 402, `{"error":{"message":"insufficient balance (1008)"}}`
	})
	cases := []struct {
		model, dur, res string
		wantDur         float64
		wantRes         string
	}{
		{"MiniMax-H3-Max", "4", "", 5, "768P"},         // Max não tem 4 s
		{"MiniMax-H3", "2", "", 4, "768P"},             // piso 4 s
		{"MiniMax-H3", "30", "", 15, "768P"},           // teto 15 s
		{"MiniMax-H3", "", "2K", 5, "2K"},              // 2K só no H3 e no MG
		{"MiniMax-H3-Highspeed", "6", "2K", 6, "768P"}, // Highspeed não tem 2K
	}
	for _, tc := range cases {
		*calls = nil
		_, _ = c.H3Video(context.Background(), tc.model, "p", tc.dur, "1:1", tc.res, "", "")
		b := (*calls)[0].Body
		if b["duration"] != tc.wantDur || b["resolution"] != tc.wantRes {
			t.Errorf("%s dur=%q res=%q → %v/%v, queria %v/%v", tc.model, tc.dur, tc.res, b["duration"], b["resolution"], tc.wantDur, tc.wantRes)
		}
	}
}

func TestH3VideoRatioDeAspectoInterno(t *testing.T) {
	for in, want := range map[string]string{"16:9": "16:9", "9:16": "9:16", "4:5": "3:4", "": "16:9", "7:3": "16:9", "21:9": "21:9"} {
		if got := h3Ratio(in); got != want {
			t.Errorf("h3Ratio(%q)=%q, queria %q", in, got, want)
		}
	}
}

func TestH3VideoErrosClassificados(t *testing.T) {
	// criar: saldo, plano sem o modelo, parâmetro, credencial
	for _, tc := range []struct {
		status int
		body   string
		want   gerr.Kind
	}{
		{402, `{"type":"error","error":{"message":"insufficient balance (1008)"}}`, gerr.Quota},
		{402, `{"type":"error","error":{"message":"the current plan tier does not support this model (2068)"}}`, gerr.Quota},
		{400, `{"type":"error","error":{"message":"invalid ratio (2013)"}}`, gerr.Config},
		{401, `{"type":"error","error":{"message":"login fail (1004)"}}`, gerr.Config},
		{422, `{"type":"error","error":{"message":"sensitive (1026)"}}`, gerr.Config},
		{500, `{"type":"error","error":{"message":"internal error (1000)"}}`, gerr.Transient},
	} {
		c, _ := mmxServer(t, func(r *http.Request, n int) (int, string) { return tc.status, tc.body })
		_, err := c.H3Video(context.Background(), "MiniMax-H3", "p", "5", "16:9", "", "", "")
		if gerr.KindOf(err) != tc.want {
			t.Errorf("status %d: classe=%v, queria %v (%v)", tc.status, gerr.KindOf(err), tc.want, err)
		}
	}
	// tarefa que falha na consulta: moderação (1026) = Config; falha genérica = Transient
	for code, want := range map[string]gerr.Kind{"1026": gerr.Config, "1000": gerr.Transient, "1008": gerr.Quota} {
		c, _ := mmxServer(t, func(r *http.Request, n int) (int, string) {
			if r.Method == "POST" {
				return 200, `{"task_id":"9"}`
			}
			return 200, `{"task":{"status":"failed","error":{"code":"` + code + `","message":"falhou"}}}`
		})
		_, err := c.H3Video(context.Background(), "MiniMax-H3", "p", "5", "16:9", "", "", "")
		if gerr.KindOf(err) != want {
			t.Errorf("task failed %s: classe=%v, queria %v", code, gerr.KindOf(err), want)
		}
	}
}

func TestH3VideoModeloEChaveInvalidos(t *testing.T) {
	c := NewMinimaxVideo("k", "http://127.0.0.1:1")
	if _, err := c.H3Video(context.Background(), "MiniMax-Hailuo-2.3", "p", "5", "16:9", "", "", ""); gerr.KindOf(err) != gerr.Config {
		t.Errorf("modelo não-H3 deveria ser Config: %v", err)
	}
	if _, err := NewMinimaxVideo("", "").H3Video(context.Background(), "MiniMax-H3", "p", "5", "16:9", "", "", ""); gerr.KindOf(err) != gerr.Config {
		t.Errorf("sem chave deveria ser Config: %v", err)
	}
}

func TestIsMinimaxH3Video(t *testing.T) {
	for in, want := range map[string]bool{"MiniMax-H3": true, "MiniMax-H3-Highspeed": true, "MiniMax-H3-Max-Turbo": true, "MiniMax-H3-Image": false, "MiniMax-Hailuo-2.3": false, "": false} {
		if IsMinimaxH3Video(in) != want {
			t.Errorf("IsMinimaxH3Video(%q) != %v", in, want)
		}
	}
}

// Quadro inicial + final: o content leva UM text e DUAS imagens (first_frame e last_frame), ratio
// adaptive. Contrato: platform.minimax.io/docs/api-reference/video-generation-v2-create.md.
func TestH3VideoComQuadroFinalMandaLastFrame(t *testing.T) {
	c, calls := mmxServer(t, func(r *http.Request, n int) (int, string) {
		if r.Method == "POST" {
			return 200, `{"task_id":"7"}`
		}
		return 200, `{"task":{"id":"7","status":"succeeded","content":{"url":"https://cdn.exemplo/par.mp4"}}}`
	})
	url, err := c.H3Video(context.Background(), "MiniMax-H3", "a câmera avança", "5", "9:16", "", "https://s3.exemplo/ini.png", "https://s3.exemplo/fim.png")
	if err != nil || url != "https://cdn.exemplo/par.mp4" {
		t.Fatalf("url=%q err=%v", url, err)
	}
	b := (*calls)[0].Body
	if b["ratio"] != "adaptive" {
		t.Fatalf("ratio=%v", b["ratio"])
	}
	content := b["content"].([]any)
	if len(content) != 3 {
		t.Fatalf("esperava text + 2 imagens, veio %d: %v", len(content), content)
	}
	first, last := content[1].(map[string]any), content[2].(map[string]any)
	if first["role"] != "first_frame" || first["image_url"].(map[string]any)["url"] != "https://s3.exemplo/ini.png" {
		t.Fatalf("first_frame=%v", first)
	}
	if last["type"] != "image_url" || last["role"] != "last_frame" || last["image_url"].(map[string]any)["url"] != "https://s3.exemplo/fim.png" {
		t.Fatalf("last_frame=%v", last)
	}
}

// Quadro final SEM inicial não existe na API: é ignorado (t2v segue só com o texto).
func TestH3VideoQuadroFinalSemInicialEIgnorado(t *testing.T) {
	c, calls := mmxServer(t, func(r *http.Request, n int) (int, string) {
		if r.Method == "POST" {
			return 200, `{"task_id":"8"}`
		}
		return 200, `{"task":{"id":"8","status":"succeeded","content":{"url":"https://cdn.exemplo/t2v.mp4"}}}`
	})
	if _, err := c.H3Video(context.Background(), "MiniMax-H3", "p", "5", "16:9", "", "", "https://s3.exemplo/fim.png"); err != nil {
		t.Fatal(err)
	}
	if n := len((*calls)[0].Body["content"].([]any)); n != 1 {
		t.Fatalf("t2v não pode levar imagem: content com %d itens", n)
	}
}
