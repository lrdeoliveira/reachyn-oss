package image

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"image"
	"image/jpeg"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// visaoFake — servidor que recusa os modelos listados em `foraDoAr` (como o provedor faz: HTTP
// 404 para modelo desativado) e responde `resposta` para os demais. Anota os modelos pedidos.
func visaoFake(t *testing.T, foraDoAr []string, resposta string, pedidos *[]string) *Client {
	t.Helper()
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = io.Copy(io.Discard, r.Body)
		modelo := strings.TrimSuffix(strings.TrimPrefix(r.URL.Path, "/models/"), ":generateContent")
		*pedidos = append(*pedidos, modelo)
		for _, m := range foraDoAr {
			if m == modelo {
				w.WriteHeader(http.StatusNotFound)
				_, _ = w.Write([]byte(`{"error":{"code":404,"message":"model is no longer available"}}`))
				return
			}
		}
		_ = json.NewEncoder(w).Encode(map[string]any{
			"candidates": []map[string]any{{"content": map[string]any{"parts": []map[string]string{{"text": resposta}}}}},
		})
	}))
	t.Cleanup(srv.Close)
	antiga := visionBaseURL
	visionBaseURL = srv.URL
	t.Cleanup(func() { visionBaseURL = antiga })

	return &Client{http: srv.Client(), googleKey: "k"}
}

// A leitura não pode voltar para a conta que saiu do Reachyn: sem a chave do Google, falha.
func TestVisaoNaoUsaAChaveAntiga(t *testing.T) {
	c := &Client{http: http.DefaultClient, minimaxKey: "k"}
	if _, err := c.VisionDescribe(context.Background(), "", "descreva", "data:image/png;base64,AA=="); err == nil {
		t.Fatal("quer erro: só a chave antiga não basta")
	}
}

func TestVisaoUsaOModeloPadrao(t *testing.T) {
	var pedidos []string
	c := visaoFake(t, nil, "uma rua", &pedidos)
	out, err := c.VisionDescribe(context.Background(), "", "descreva", "data:image/png;base64,AA==")
	if err != nil || out != "uma rua" {
		t.Fatalf("veio %q, %v", out, err)
	}
	if len(pedidos) != 1 || pedidos[0] != defaultVisionModel {
		t.Fatalf("pedidos: %v", pedidos)
	}
}

// O caso que derrubou a leitura em produção: o modelo padrão sai do ar no provedor.
func TestVisaoCaiNaReservaQuandoOModeloERecusado(t *testing.T) {
	var pedidos []string
	c := visaoFake(t, []string{defaultVisionModel}, "uma rua", &pedidos)
	out, err := c.VisionDescribe(context.Background(), "", "descreva", "data:image/png;base64,AA==")
	if err != nil || out != "uma rua" {
		t.Fatalf("veio %q, %v", out, err)
	}
	if strings.Join(pedidos, ",") != defaultVisionModel+","+reservaVisionModel {
		t.Fatalf("pedidos: %v", pedidos)
	}
}

func TestVisaoDevolveErroQuandoAReservaTambemERecusada(t *testing.T) {
	var pedidos []string
	c := visaoFake(t, []string{defaultVisionModel, reservaVisionModel}, "", &pedidos)
	if _, err := c.VisionDescribe(context.Background(), "", "descreva", "data:image/png;base64,AA=="); err == nil {
		t.Fatal("quer erro")
	}
	if len(pedidos) != 2 {
		t.Fatalf("pedidos: %v", pedidos)
	}
}

func TestVisaoTiraOBlocoDeRaciocinio(t *testing.T) {
	var pedidos []string
	c := visaoFake(t, nil, "<think>hmm\nvejamos</think>\numa rua", &pedidos)
	out, _ := c.VisionDescribe(context.Background(), "", "descreva", "data:image/png;base64,AA==")
	if out != "uma rua" {
		t.Fatalf("veio %q", out)
	}
}

func TestReduzirDataURL(t *testing.T) {
	// Imagem grande com ruído (não comprime): passa do limite de bytes e de lado.
	grande := image.NewRGBA(image.Rect(0, 0, 2600, 1400))
	seed := uint32(1)
	for i := range grande.Pix {
		seed = seed*1664525 + 1013904223
		grande.Pix[i] = uint8(seed >> 24)
	}
	var buf bytes.Buffer
	if err := jpeg.Encode(&buf, grande, &jpeg.Options{Quality: 95}); err != nil {
		t.Fatal(err)
	}
	if buf.Len() <= visaoBytesMax {
		t.Fatalf("a imagem de teste precisa passar do limite, veio %d", buf.Len())
	}
	entrada := "data:image/jpeg;base64," + base64.StdEncoding.EncodeToString(buf.Bytes())

	saida := reduzirDataURL(entrada)
	bruto, err := base64.StdEncoding.DecodeString(strings.TrimPrefix(saida, "data:image/jpeg;base64,"))
	if err != nil {
		t.Fatal(err)
	}
	cfg, _, err := image.DecodeConfig(bytes.NewReader(bruto))
	if err != nil {
		t.Fatal(err)
	}
	if cfg.Width != visaoLadoMax || cfg.Height != 1400*visaoLadoMax/2600 {
		t.Errorf("tamanho: %dx%d", cfg.Width, cfg.Height)
	}

	// O que não dá para tratar volta intacto.
	for _, u := range []string{
		"data:image/png;base64,AA==",                               // pequena: não mexe
		"https://exemplo/x.jpg",                                    // não é data URL
		"data:image/webp;base64," + strings.Repeat("QUJD", 200000), // formato sem decodificador
	} {
		if reduzirDataURL(u) != u {
			t.Errorf("devia voltar intacto: %.40s", u)
		}
	}
}
