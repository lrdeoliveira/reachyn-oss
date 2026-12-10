package mesh

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"math/rand/v2"
	"net/http"
	"net/url"
	"strings"
	"time"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

// 🧍 Malha 3D Humana Riggada — Meta SAM 3D Body (ComfyUI-SAM3DBody) no ComfyUI.
//
// Medido no máquina local em 2026-12-09 (hybrid MPS backbone DINOv3 + CPU-MHR float64):
//   - inferência: ~3,06 s por imagem → malha humana (18.439 vértices, 36.874 faces) + rig MHR
//     completo de 127 ossos e pesos de skinning;
//   - exportação via bpy: ~0,12 s → grava `<prefixo>.fbx` (riggado para Blender/Unity) e o
//     companheiro `<prefixo>.glb` (para o viewer Three.js do Reachyn) no diretório output do ComfyUI.
//
// Licença: wrapper MIT + Meta SAM License (uso comercial permitido).

var nosSAM3DBody = []string{"LoadSAM3DBodyModel", "SAM3DBodyProcess", "SAM3DBodyExportFBX"}

// sam3dBodyGraph — grafo API do ComfyUI-SAM3DBody:
// LoadImage → LoadSAM3DBodyModel → SAM3DBodyProcess → SAM3DBodyExportFBX (grava .fbx + .glb).
func sam3dBodyGraph(imagem, prefixo string) map[string]any {
	return map[string]any{
		"1": map[string]any{
			"class_type": "LoadImage",
			"inputs":     map[string]any{"image": imagem},
		},
		"2": map[string]any{
			"class_type": "LoadSAM3DBodyModel",
			"inputs":     map[string]any{"precision": "fp32"},
		},
		"3": map[string]any{
			"class_type": "SAM3DBodyProcess",
			"inputs": map[string]any{
				"model":          []any{"2", 0},
				"image":          []any{"1", 0},
				"bbox_threshold": 0.8,
				"inference_type": "full",
			},
		},
		"4": map[string]any{
			"class_type": "SAM3DBodyExportFBX",
			"inputs": map[string]any{
				"mesh_data":       []any{"3", 0},
				"output_filename": prefixo + ".fbx",
			},
		},
	}
}

// NosSAM3DBody — verifica se o ComfyUI expõe os 3 nós do SAM 3D Body.
func (c *Client) NosSAM3DBody(ctx context.Context) ([]string, error) {
	info, err := c.catalogo(ctx)
	if err != nil {
		return nil, err
	}
	var achados []string
	for _, n := range nosSAM3DBody {
		if _, ok := info[n]; ok {
			achados = append(achados, n)
		}
	}
	if len(achados) < len(nosSAM3DBody) {
		return nil, nil
	}
	return achados, nil
}

// esperarConclusao — aguarda o prompt_id finalizar no /history/<id> do ComfyUI.
// Diferente do SaveGLB (que publica em ui.3d), o SAM3DBodyExportFBX grava diretamente
// `<prefixo>.fbx` e `<prefixo>.glb` na raiz do output do ComfyUI; aqui esperamos o status
// `completed=true` (ou erro do servidor) e depois baixamos os dois arquivos pelo nome exato.
func (c *Client) esperarConclusao(ctx context.Context, promptID string) error {
	tick := time.NewTicker(2 * time.Second)
	defer tick.Stop()
	for {
		select {
		case <-ctx.Done():
			return fmt.Errorf("malha corpo 3D: %w", ctx.Err())
		case <-tick.C:
			req, _ := http.NewRequestWithContext(ctx, http.MethodGet, c.comfyURL+"/history/"+url.PathEscape(promptID), nil)
			resp, err := comfyHTTP.Do(req)
			if err != nil {
				continue
			}
			raw, _ := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
			resp.Body.Close()
			var hist map[string]struct {
				Status struct {
					StatusStr string  `json:"status_str"`
					Completed bool    `json:"completed"`
					Messages  [][]any `json:"messages"`
				} `json:"status"`
			}
			if json.Unmarshal(raw, &hist) != nil {
				continue
			}
			entry, ok := hist[promptID]
			if !ok {
				continue
			}
			if strings.EqualFold(entry.Status.StatusStr, "error") {
				return fmt.Errorf("malha corpo 3D: o ComfyUI reportou erro na execução (%s)", promptID)
			}
			if entry.Status.Completed || strings.EqualFold(entry.Status.StatusStr, "success") {
				return nil
			}
		}
	}
}

// MalhaCorpo — imagem de corpo humano → (glb, fbx) riggados via SAM 3D Body no ComfyUI.
func (c *Client) MalhaCorpo(ctx context.Context, imageURL string) (glb []byte, fbx []byte, err error) {
	if c.comfyURL == "" {
		return nil, nil, gerr.Configf("malha corpo 3D: ComfyUI não configurado (COMFY_URL)")
	}
	if strings.TrimSpace(imageURL) == "" {
		return nil, nil, gerr.Configf("malha corpo 3D: escolha a imagem do personagem")
	}
	nome, err := c.upload(ctx, imageURL, fmt.Sprintf("sam3d_%d.png", rand.Int64N(1<<50)))
	if err != nil {
		return nil, nil, fmt.Errorf("malha corpo 3D: imagem base: %w", err)
	}
	prefixo := fmt.Sprintf("sam3d_body_%d", rand.Int64N(1<<40))
	grafo := sam3dBodyGraph(nome, prefixo)
	body, _ := json.Marshal(map[string]any{"prompt": grafo})
	req, _ := http.NewRequestWithContext(ctx, http.MethodPost, c.comfyURL+"/prompt", bytes.NewReader(body))
	req.Header.Set("Content-Type", "application/json")
	resp, err := comfyHTTP.Do(req)
	if err != nil {
		return nil, nil, fmt.Errorf("malha corpo 3D: %w", err)
	}
	defer resp.Body.Close()
	raw, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	var queued struct {
		PromptID string `json:"prompt_id"`
	}
	if jerr := json.Unmarshal(raw, &queued); jerr != nil || queued.PromptID == "" {
		return nil, nil, fmt.Errorf("malha corpo 3D: %w", naoEhComfy(resp.StatusCode, raw))
	}
	log.Printf("malha corpo 3D (SAM 3D Body): enfileirada (%s, prefixo=%s)", queued.PromptID, prefixo)

	if err := c.esperarConclusao(ctx, queued.PromptID); err != nil {
		return nil, nil, err
	}
	fbxBytes, _, err := c.baixar(ctx, prefixo+".fbx", "")
	if err != nil {
		return nil, nil, fmt.Errorf("malha corpo 3D: baixar FBX: %w", err)
	}
	glbBytes, _, gerrDown := c.baixar(ctx, prefixo+".glb", "")
	if gerrDown != nil {
		return nil, nil, fmt.Errorf("malha corpo 3D: baixar GLB: %w", gerrDown)
	}
	return glbBytes, fbxBytes, nil
}
