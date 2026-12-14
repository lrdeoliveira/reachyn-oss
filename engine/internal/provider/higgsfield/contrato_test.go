package higgsfield

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"testing"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

// Contrato com a doc oficial (testdata/esquemas.json, lido em 2026-12-11): todo campo que um
// endpoint da tabela pode mandar existe no schema daquele workflow, e todo valor de enum que a
// tabela usa (aspecto, resolução/modo, extras) é aceito. Schema fechado = campo errado é 422.
func TestTabelaBateComOsEsquemasDaDoc(t *testing.T) {
	raw, err := os.ReadFile("testdata/esquemas.json")
	if err != nil {
		t.Fatal(err)
	}
	var doc struct {
		Endpoints map[string]struct {
			Props []string         `json:"props"`
			Enums map[string][]any `json:"enums"`
		} `json:"endpoints"`
	}
	if err := json.Unmarshal(raw, &doc); err != nil {
		t.Fatal(err)
	}
	confere := func(path string, campos map[string][]any) {
		esq, ok := doc.Endpoints[path]
		if !ok {
			t.Errorf("%s: endpoint não existe na doc", path)
			return
		}
		tem := map[string]bool{}
		for _, p := range esq.Props {
			tem[p] = true
		}
		for campo, valores := range campos {
			if !tem[campo] {
				t.Errorf("%s: campo %q não existe no schema", path, campo)
				continue
			}
			enum, temEnum := esq.Enums[campo]
			if !temEnum {
				continue
			}
			for _, v := range valores {
				achou := false
				for _, e := range enum {
					if e == v {
						achou = true
					}
				}
				if !achou {
					t.Errorf("%s: %s=%v fora do enum %v", path, campo, v, enum)
				}
			}
		}
	}
	lista := func(xs []string) []any {
		out := make([]any, len(xs))
		for i, x := range xs {
			out[i] = x
		}
		return out
	}
	for id, f := range families {
		if f.Base == "" {
			t.Errorf("%s: sem base", id)
		}
		for _, ep := range []*Endpoint{f.Text, f.Image} {
			if ep == nil {
				continue
			}
			c := map[string][]any{"prompt": nil}
			if len(ep.Aspects) > 0 {
				c["aspect_ratio"] = lista(ep.Aspects)
			}
			if ep.DurMax > 0 || len(ep.DurEnum) > 0 {
				c["duration"] = nil
			}
			if ep.ImageField != "" {
				c[ep.ImageField] = nil
			}
			if len(ep.Res) > 0 {
				c[campoRes(ep.ResField)] = lista(ep.Res)
			}
			for k, v := range ep.Extra {
				if _, ok := v.(string); ok {
					c[k] = []any{v}
				} else {
					c[k] = nil
				}
			}
			confere(f.Base+ep.Suffix, c)
		}
		if r := f.Ref; r != nil {
			c := map[string][]any{"prompt": nil, "duration": nil, "aspect_ratio": lista(r.Aspects)}
			if r.ImageMax > 0 {
				c["image_urls"] = nil
			}
			if r.VideoMax > 0 {
				c["video_urls"] = nil
			}
			if len(r.Resolutions) > 0 {
				c[campoRes(r.ResField)] = lista(r.Resolutions)
			}
			confere(f.Base+r.Suffix, c)
		}
	}
}

// A variante do id ("base@480p") vira o campo certo, e só quando o schema a aceita.
func TestVarianteDoId(t *testing.T) {
	f, ok := Lookup("alibaba/wan-3.0@480p")
	if !ok {
		t.Fatal("lookup com variante")
	}
	_, b, _ := f.Build("x", "9:16", "5", nil)
	if b["resolution"] != "480p" {
		t.Errorf("t2v: %v", b)
	}
	k, _ := Lookup("kling-video/o3@std")
	_, b, _ = k.BuildRef("x", "9:16", "5", "", nil, []string{"https://m/v.mp4"})
	if b["mode"] != "std" || b["resolution"] != nil {
		t.Errorf("kling usa mode: %v", b)
	}
	i, _ := Lookup("ideogram/v4.0@turbo")
	_, b, _ = i.Build("x", "1:1", "", nil)
	if b["rendering_speed"] != "TURBO" {
		t.Errorf("caixa do enum: %v", b)
	}
	h, _ := Lookup("minimax/hailuo-2.3/standard@720p")
	_, b, _ = h.Build("x", "", "6", nil)
	if _, tem := b["resolution"]; tem {
		t.Error("modelo sem resolução no schema não pode receber o campo")
	}
	l, _ := Lookup("lightricks/ltx-2.5/fast@1080p")
	p, b, _ := l.Build("a slow pan over a quiet lake at dawn", "", "", nil)
	if p != "lightricks/ltx-2.5/text-to-video/fast" || b["duration"] != 6 {
		t.Errorf("ltx: %s %v", p, b)
	}
}

// Família só com imagem (Kling 2.5 Turbo Standard) pedida sem referência: erro claro, sem pânico.
func TestSoImagemSemReferenciaEErro(t *testing.T) {
	f, _ := Lookup("kling-video/v2.5-turbo/standard@720p")
	if _, _, err := f.Build("um gato andando", "9:16", "5", nil); err == nil {
		t.Fatal("esperava erro: o modelo só anima imagem")
	}
	if p, _, err := f.Build("um gato andando", "", "5", []string{"https://m/a.png"}); err != nil || p != "kling-video/v2.5-turbo/standard/image-to-video" {
		t.Fatalf("i2v: %s %v", p, err)
	}
}

// Envio recusado por saldo (403) marca a carteira como zerada; o próximo envio aceito desmarca.
func TestSemSaldoMarcaEDesmarca(t *testing.T) {
	semSaldo.Store(0)
	resp := &http.Response{StatusCode: http.StatusForbidden, Body: io.NopCloser(strings.NewReader(`{"detail":"insufficient balance"}`))}
	_ = httpError("consulta", resp)
	if !SemSaldoDesde().IsZero() {
		t.Fatal("403 numa consulta não diz nada do saldo")
	}
	resp.Body = io.NopCloser(strings.NewReader(`{"detail":"insufficient balance"}`))
	_ = httpError("envio", resp)
	if SemSaldoDesde().IsZero() {
		t.Fatal("403 no envio deveria marcar sem saldo")
	}
	// 403 que fala explicitamente de permissão NÃO marca e vira erro de configuração distinto.
	LimparSemSaldo()
	resp.Body = io.NopCloser(strings.NewReader(`{"detail":"You do not have permission to use this model"}`))
	if err := httpError("envio", resp); gerr.KindOf(err) != gerr.Config || strings.Contains(err.Error(), "saldo") {
		t.Fatalf("403 sem saldo deveria ser permissão: %v", err)
	}
	if !SemSaldoDesde().IsZero() {
		t.Fatal("403 de permissão não pode marcar sem saldo")
	}
	// Corpo desconhecido/vazio: vale a doc (403 = saldo insuficiente).
	resp.Body = io.NopCloser(strings.NewReader(``))
	if err := httpError("envio", resp); gerr.KindOf(err) != gerr.Quota || SemSaldoDesde().IsZero() {
		t.Fatalf("403 sem corpo deveria ser saldo: %v", err)
	}
	LimparSemSaldo()
	resp.Body = io.NopCloser(strings.NewReader(`{"detail":"Not enough credits"}`))
	_ = httpError("envio", resp)
	if SemSaldoDesde().IsZero() {
		t.Fatal("403 com 'not enough credits' deveria marcar")
	}
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte(`{"status":"queued","request_id":"r1"}`))
	}))
	defer srv.Close()
	c := &Client{base: srv.URL, http: srv.Client()}
	if _, err := c.submit(context.Background(), "x", map[string]any{"prompt": "a"}, "k"); err != nil {
		t.Fatal(err)
	}
	if !SemSaldoDesde().IsZero() {
		t.Fatal("envio aceito deveria desmarcar")
	}
}
