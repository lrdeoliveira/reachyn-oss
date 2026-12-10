package mesh

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestSAM3DBodyGraphEstrutura(t *testing.T) {
	g := sam3dBodyGraph("dancer.png", "sam3d_body_42")
	for _, id := range []string{"1", "2", "3", "4"} {
		if _, ok := g[id]; !ok {
			t.Fatalf("nó %s ausente no grafo SAM 3D Body", id)
		}
	}
	exp := g["4"].(map[string]any)["inputs"].(map[string]any)
	if exp["output_filename"] != "sam3d_body_42.fbx" {
		t.Errorf("output_filename inesperado: %v", exp["output_filename"])
	}
}

func TestNosSAM3DBody(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path == "/object_info" {
			_ = json.NewEncoder(w).Encode(map[string]any{
				"LoadSAM3DBodyModel": map[string]any{},
				"SAM3DBodyProcess":   map[string]any{},
				"SAM3DBodyExportFBX": map[string]any{},
			})
			return
		}
		http.NotFound(w, r)
	}))
	defer srv.Close()

	nos, err := New(srv.URL).NosSAM3DBody(context.Background())
	if err != nil {
		t.Fatalf("NosSAM3DBody falhou: %v", err)
	}
	if len(nos) != 3 {
		t.Fatalf("esperava 3 nós, veio %v", nos)
	}
}
