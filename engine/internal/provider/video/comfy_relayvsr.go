package video

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"math/rand/v2"
	"net/http"
	"path"
	"strings"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

// RelayVSR 2× — MELHORAR VÍDEO pronto, pesos abertos no ComfyUI (2026-12-10), pra GPU do servidor remoto
// Turbo (G4). Receita do template oficial "utility_relayvsr_video_x2_upscale": o vídeo é aberto
// em quadros (GetVideoComponents), condicionado no modelo, 1 passo de amostragem (euler/simple,
// CFG 1) e decodificado pelo VAE próprio do RelayVSR, que soma o detalhe à ampliação bicúbica de
// cada quadro. O SOM e os quadros por segundo do original são remontados no vídeo de saída.
//
// Pesos (pasta do ComfyUI → arquivo), huggingface.co/Comfy-Org/RelayVSR (Apache 2.0):
//
//	diffusion_models/relayvsr_x2_lightx2v_int8_convrot.safetensors
//	vae/relayvsr_flash_vae_x2_fp32.safetensors
const RelayVSRModel = "relayvsr-2x"

const (
	relayVSRUNET = "relayvsr_x2_lightx2v_int8_convrot.safetensors"
	relayVSRVAE  = "relayvsr_flash_vae_x2_fp32.safetensors"
)

func relayVSRGraph(videoName string, seed int64) map[string]any {
	no := func(classe string, in map[string]any) map[string]any {
		return map[string]any{"class_type": classe, "inputs": in}
	}
	return map[string]any{
		"in":   no("LoadVideo", map[string]any{"file": videoName}),
		"comp": no("GetVideoComponents", map[string]any{"video": []any{"in", 0}}),
		"unet": no("UNETLoader", map[string]any{"unet_name": relayVSRUNET, "weight_dtype": "default"}),
		"vae":  no("VAELoader", map[string]any{"vae_name": relayVSRVAE}),
		"cnd":  no("RelayVSRConditioning", map[string]any{"model": []any{"unet", 0}, "images": []any{"comp", 0}}),
		"ks": no("KSampler", map[string]any{
			"model": []any{"unet", 0}, "positive": []any{"cnd", 0}, "negative": []any{"cnd", 0},
			"latent_image": []any{"cnd", 1}, "seed": seed, "steps": 1, "cfg": 1.0,
			"sampler_name": "euler", "scheduler": "simple", "denoise": 1.0}),
		"dec": no("VSRDecode", map[string]any{
			"vae": []any{"vae", 0}, "samples": []any{"ks", 0}, "images": []any{"comp", 0}, "detail": 1.0}),
		"vid": no("CreateVideo", map[string]any{
			"images": []any{"dec", 0}, "audio": []any{"comp", 1}, "fps": []any{"comp", 2}}),
		"out": no("SaveVideo", map[string]any{
			"video": []any{"vid", 0}, "filename_prefix": "video/RelayVSR", "format": "auto", "codec": "auto"}),
	}
}

// ComfyUpscaleVideo — amplia 2× um vídeo do acervo e devolve os BYTES (o caller persiste). Mesmo
// caminho da prévia: o ComfyUI não busca URL, então o vídeo é baixado e subido pro input/ dele.
// Sem fallback: é escolha explícita do operador.
func (c *Client) ComfyUpscaleVideo(ctx context.Context, modelo, videoURL string) ([]byte, string, error) {
	if c.comfyURL == "" {
		return nil, "", gerr.Configf("melhorar vídeo: motor local não configurado (COMFY_URL)")
	}
	if modelo != RelayVSRModel {
		return nil, "", gerr.Configf("melhorar vídeo: fluxo desconhecido %q (allowlist: %s)", modelo, RelayVSRModel)
	}
	if strings.TrimSpace(videoURL) == "" {
		return nil, "", gerr.Configf("melhorar vídeo: escolha o vídeo a melhorar")
	}
	ext := strings.ToLower(path.Ext(strings.SplitN(videoURL, "?", 2)[0]))
	if ext == "" || len(ext) > 5 {
		ext = ".mp4"
	}
	name, err := c.comfyUploadFile(ctx, videoURL, fmt.Sprintf("vsr_%d%s", rand.Int64N(1<<50), ext), 500<<20)
	if err != nil {
		return nil, "", fmt.Errorf("melhorar vídeo: %w", err)
	}
	body, _ := json.Marshal(map[string]any{"prompt": relayVSRGraph(name, rand.Int64N(1<<62))})
	req, _ := http.NewRequestWithContext(ctx, http.MethodPost, c.comfyURL+"/prompt", bytes.NewReader(body))
	req.Header.Set("Content-Type", "application/json")
	resp, err := comfyVideoHTTP.Do(req)
	if err != nil {
		return nil, "", fmt.Errorf("melhorar vídeo: %w", err)
	}
	defer resp.Body.Close()
	var queued struct {
		PromptID string `json:"prompt_id"`
	}
	raw, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if jerr := json.Unmarshal(raw, &queued); jerr != nil || queued.PromptID == "" {
		return nil, "", fmt.Errorf("melhorar vídeo: %w", naoEhComfy(resp.StatusCode, raw))
	}
	log.Printf("melhorar vídeo: enfileirado (%s) — %s", queued.PromptID, modelo)
	filename, subfolder, err := c.comfyWaitMedia(ctx, queued.PromptID)
	if err != nil {
		return nil, "", err
	}

	return c.comfyFetch(ctx, filename, subfolder)
}
