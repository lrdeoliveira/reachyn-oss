package mesh

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

var glbFalso = append([]byte("glTF"), make([]byte, 60)...)

// provedorFalso — servidor que imita Tripo e Meshy: cria a tarefa, responde "em andamento" na
// 1ª consulta e "pronto" na 2ª, e serve o GLB. Conta consultas e guarda o corpo do pedido.
func provedorFalso(t *testing.T, chave string) (*httptest.Server, *atomic.Int32, *map[string]any) {
	t.Helper()
	var consultas atomic.Int32
	pedido := map[string]any{}
	var srv *httptest.Server
	srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/model.glb" {
			_, _ = w.Write(glbFalso)
			return
		}
		if r.Header.Get("Authorization") != "Bearer "+chave {
			w.WriteHeader(http.StatusUnauthorized)
			_, _ = w.Write([]byte(`{"message":"invalid key"}`))
			return
		}
		switch {
		case r.Method == http.MethodPost && r.URL.Path == "/tripo/generation/image-to-model":
			_ = json.NewDecoder(r.Body).Decode(&pedido)
			_, _ = w.Write([]byte(`{"code":0,"data":{"task_id":"t1"}}`))
		case r.URL.Path == "/tripo/tasks/t1":
			if consultas.Add(1) < 2 {
				_, _ = w.Write([]byte(`{"code":0,"data":{"status":"running","progress":40}}`))
				return
			}
			_, _ = w.Write([]byte(`{"code":0,"data":{"status":"success","progress":100,"credits_consumed":30,"output":{"model_url":"` + srv.URL + `/model.glb"}}}`))
		case r.Method == http.MethodPost && r.URL.Path == "/meshy/image-to-3d":
			_ = json.NewDecoder(r.Body).Decode(&pedido)
			_, _ = w.Write([]byte(`{"result":"m1"}`))
		case r.URL.Path == "/meshy/image-to-3d/m1":
			if consultas.Add(1) < 2 {
				_, _ = w.Write([]byte(`{"status":"IN_PROGRESS","progress":50}`))
				return
			}
			_, _ = w.Write([]byte(`{"status":"SUCCEEDED","consumed_credits":30,"model_urls":{"glb":"` + srv.URL + `/model.glb"}}`))
		default:
			w.WriteHeader(http.StatusNotFound)
		}
	}))
	t.Cleanup(srv.Close)
	tripoAntes, meshyAntes, intAntes := tripoBase, meshyBase, nuvemIntervalo
	tripoBase, meshyBase, nuvemIntervalo = srv.URL+"/tripo", srv.URL+"/meshy", time.Millisecond
	t.Cleanup(func() { tripoBase, meshyBase, nuvemIntervalo = tripoAntes, meshyAntes, intAntes })
	return srv, &consultas, &pedido
}

func TestMalhaNuvem_TripoEMeshyDevolvemGLB(t *testing.T) {
	for _, prov := range []string{"tripo", "meshy"} {
		t.Run(prov, func(t *testing.T) {
			_, consultas, pedido := provedorFalso(t, "k")
			c := New("").WithNuvem("k", "k")
			data, ext, err := c.MalhaNuvem(context.Background(), prov, "https://s3.exemplo/img.jpg")
			if err != nil {
				t.Fatalf("erro: %v", err)
			}
			if ext != "glb" || string(data[:4]) != "glTF" {
				t.Fatalf("esperava GLB, veio ext=%q", ext)
			}
			if consultas.Load() != 2 {
				t.Fatalf("esperava 2 consultas (andamento → pronto), foram %d", consultas.Load())
			}
			campo := map[string]string{"tripo": "input", "meshy": "image_url"}[prov]
			if (*pedido)[campo] != "https://s3.exemplo/img.jpg" {
				t.Fatalf("imagem não foi no campo %q: %v", campo, *pedido)
			}
		})
	}
}

func TestMalhaNuvem_SemChaveEhErroDeConfig(t *testing.T) {
	c := New("")
	_, _, err := c.MalhaNuvem(context.Background(), "meshy", "https://s3.exemplo/img.jpg")
	if err == nil || gerr.KindOf(err) != gerr.Config || !strings.Contains(err.Error(), "MESHY_API_KEY") {
		t.Fatalf("esperava erro de config citando MESHY_API_KEY, veio %v", err)
	}
	if _, err := c.NuvemNos("tripo"); err == nil {
		t.Fatal("health do Tripo sem chave deveria falhar")
	}
	if c.Ligado() {
		t.Fatal("sem motor nenhum, Ligado() deveria ser false")
	}
	if !New("").WithNuvem("x", "").Ligado() {
		t.Fatal("com chave do Tripo, Ligado() deveria ser true")
	}
}

func TestMalhaNuvem_ChaveRecusadaEhConfig(t *testing.T) {
	provedorFalso(t, "certa")
	_, _, err := New("").WithNuvem("errada", "").MalhaNuvem(context.Background(), "tripo", "https://s3.exemplo/img.jpg")
	if err == nil || gerr.KindOf(err) != gerr.Config {
		t.Fatalf("chave recusada deveria ser erro de config, veio %v", err)
	}
}

func TestEhNuvem(t *testing.T) {
	for m, quer := range map[string]bool{"tripo": true, "Meshy": true, "trellis2": false, "": false, "remoto:hunyuan3d": false} {
		if EhNuvem(m) != quer {
			t.Errorf("EhNuvem(%q) = %v", m, !quer)
		}
	}
}

func TestMalhaNuvem_SaldoZeradoComHTTP403EhCotaELimpo(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusForbidden)
		_, _ = w.Write([]byte(`{"code":2010,"status":"error","message":"Insufficient balance","suggestion":"Please top up your balance","request_id":"abc123"}`))
	}))
	t.Cleanup(srv.Close)
	antes := tripoBase
	tripoBase = srv.URL
	t.Cleanup(func() { tripoBase = antes })

	_, _, err := New("").WithNuvem("k", "").MalhaNuvem(context.Background(), "tripo", "https://s3.exemplo/img.jpg")
	if err == nil || gerr.KindOf(err) != gerr.Quota {
		t.Fatalf("saldo zerado (403) deveria ser Quota, veio %v (kind %v)", err, gerr.KindOf(err))
	}
	// O detalhe (log) guarda o corpo; a classe Quota vira mensagem genérica na borda.
	if !strings.Contains(gerr.Detail(err), "Insufficient balance") {
		t.Fatalf("o detalhe do log deveria guardar a resposta do provedor: %s", gerr.Detail(err))
	}
}

func TestMalhaNuvem_ChaveRecusadaNaoVazaProvedorNemJSON(t *testing.T) {
	provedorFalso(t, "certa")
	_, _, err := New("").WithNuvem("errada", "").MalhaNuvem(context.Background(), "tripo", "https://s3.exemplo/img.jpg")
	if err == nil {
		t.Fatal("esperava erro")
	}
	for _, proibido := range []string{"Tripo", "Meshy", "{", "request_id"} {
		if strings.Contains(err.Error(), proibido) {
			t.Fatalf("mensagem pública vaza %q: %s", proibido, err.Error())
		}
	}
}
