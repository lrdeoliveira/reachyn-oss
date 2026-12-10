package mesh

import (
	"context"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestMalhaViaMLXFallback(t *testing.T) {
	imgSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		_, _ = w.Write([]byte("\x89PNG\r\n\x1a\nFAKEPNG"))
	}))
	defer imgSrv.Close()

	mlxSrv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Method != http.MethodPost || r.URL.Path != "/generate" {
			http.NotFound(w, r)
			return
		}
		_, _ = w.Write([]byte("glTF\x02\x00\x00\x00FAKE_GLB_DATA"))
	}))
	defer mlxSrv.Close()

	c := New("").WithMLX(mlxSrv.URL)
	if !c.Ligado() {
		t.Fatalf("cliente com MLX_3D_URL deveria reportar Ligado()=true")
	}
	glb, ext, err := c.Malha(context.Background(), imgSrv.URL+"/char.png", 42)
	if err != nil {
		t.Fatalf("Malha via MLX falhou: %v", err)
	}
	if ext != "glb" || string(glb[:4]) != "glTF" {
		t.Fatalf("GLB inválido: ext=%q header=%q", ext, string(glb[:4]))
	}
}
