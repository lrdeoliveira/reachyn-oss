package mesh

import (
	"bytes"
	"context"
	_ "embed"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"math/rand/v2"
	"net/http"
	"strings"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

// 🧊 Malha COM TEXTURA — Pixal3D + TRELLIS.2 (workflow 3d-01 dos workflows locais do ComfyUI,
// convertido do template oficial "3d_pixal3d_trellis2_image_to_model" e ajustado pro máquina local de 16 GB:
// textura 2048, remalha 512, upsample 1024, 200 mil faces). Medido em 2026-12-05 no máquina local:
// 21 min para um baú 1024 px, GLB de 20 MB com textura fiel à imagem e o lado oculto coerente.
//
// Diferente do Hunyuan (forma crua), sai pronto pra usar. Exige GPU grande (não cabe em 8 GB).
// Licença do TRELLIS.2 = MIT; a do Pixal3D não foi localizada (ver PLANO.md).
//
//go:embed trellis2.api.json
var trellis2JSON []byte

// trellis2HQ — os números do template oficial, que o máquina local de 16 GB não aguenta e a GPU do servidor remoto
// Turbo (G4) aguenta: textura 4096, upsample 1536, remalha 768, 700 mil faces. Modelo
// "trellis2-hq" (no catálogo, "servidor:trellis2-hq"). Mesmos pesos do "trellis2".
var trellis2HQ = map[string]struct {
	campo string
	valor int
}{
	"PrimitiveInt":          {"value", 4096},
	"Trellis2UpsampleStage": {"target_resolution", 1536},
	"RemeshMesh":            {"resolution", 768},
	"DecimateMesh":          {"target_face_count", 700000},
}

// trellis2Graph — grafo com a imagem, o prefixo de saída e as sementes do pedido. hq = números
// do template oficial (trellis2HQ) em vez dos ajustados pro máquina local.
func trellis2Graph(imagem, prefixo string, seed int64, hq bool) (map[string]any, error) {
	var g map[string]any
	if err := json.Unmarshal(trellis2JSON, &g); err != nil {
		return nil, fmt.Errorf("malha com textura: grafo embutido inválido: %w", err)
	}
	for _, v := range g {
		no, _ := v.(map[string]any)
		in, _ := no["inputs"].(map[string]any)
		if ajuste, ok := trellis2HQ[fmt.Sprint(no["class_type"])]; ok && hq {
			in[ajuste.campo] = ajuste.valor
		}
		switch no["class_type"] {
		case "LoadImage":
			in["image"] = imagem
		case "Save3DAdvanced":
			in["filename_prefix"] = "mesh/" + prefixo
		case "KSampler":
			if _, fixo := in["seed"].([]any); !fixo {
				in["seed"] = seed
			}
		}
	}
	return g, nil
}

// MalhaTextura — imagem → GLB texturizado no ComfyUI. Mesmo contrato do Malha (bytes + ext).
func (c *Client) MalhaTextura(ctx context.Context, imageURL string, seed int64) ([]byte, string, error) {
	return c.malhaTextura(ctx, imageURL, seed, false)
}

// MalhaTexturaHQ — o mesmo, com os números do template oficial (trellis2HQ). Só pra GPU grande.
func (c *Client) MalhaTexturaHQ(ctx context.Context, imageURL string, seed int64) ([]byte, string, error) {
	return c.malhaTextura(ctx, imageURL, seed, true)
}

func (c *Client) malhaTextura(ctx context.Context, imageURL string, seed int64, hq bool) ([]byte, string, error) {
	if c.comfyURL == "" {
		return nil, "", gerr.Configf("malha com textura: ComfyUI não configurado (COMFY_URL)")
	}
	if strings.TrimSpace(imageURL) == "" {
		return nil, "", gerr.Configf("malha 3D: escolha a imagem que vai virar objeto")
	}
	nome, err := c.upload(ctx, imageURL, fmt.Sprintf("malha_%d.png", rand.Int64N(1<<50)))
	if err != nil {
		return nil, "", fmt.Errorf("malha com textura: imagem base: %w", err)
	}
	if seed <= 0 {
		seed = rand.Int64N(1 << 50)
	}
	prefixo := fmt.Sprintf("fox_%d", rand.Int64N(1<<40))
	grafo, err := trellis2Graph(nome, prefixo, seed, hq)
	if err != nil {
		return nil, "", err
	}
	body, _ := json.Marshal(map[string]any{"prompt": grafo})
	req, _ := http.NewRequestWithContext(ctx, http.MethodPost, c.comfyURL+"/prompt", bytes.NewReader(body))
	req.Header.Set("Content-Type", "application/json")
	resp, err := comfyHTTP.Do(req)
	if err != nil {
		return nil, "", fmt.Errorf("malha com textura: %w", err)
	}
	defer resp.Body.Close()
	var queued struct {
		PromptID string `json:"prompt_id"`
	}
	raw, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if jerr := json.Unmarshal(raw, &queued); jerr != nil || queued.PromptID == "" {
		// O ComfyUI recusa o grafo inteiro quando falta um modelo ou nó, e diz qual.
		return nil, "", fmt.Errorf("malha com textura: %w", naoEhComfy(resp.StatusCode, raw))
	}
	log.Printf("malha com textura: enfileirada (%s)", queued.PromptID)

	arquivo, subpasta, err := c.esperar(ctx, queued.PromptID, prefixo)
	if err != nil {
		return nil, "", err
	}
	return c.baixar(ctx, arquivo, subpasta)
}
