package music

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"math/rand/v2"
	"net/http"
	"net/url"
	"os"
	"strings"
	"time"
)

var comfyMusicHTTP = &http.Client{Timeout: 900 * time.Second}

func yue2Ckpt() string {
	if v := strings.TrimSpace(os.Getenv("COMFY_YUE2_CKPT")); v != "" {
		return v
	}
	return "yue2_3b_int8_convrot.safetensors"
}

// yue2Graph monta o workflow oficial YuE2 3B INT8 (1 único checkpoint, ~4 GB VRAM/RAM).
func yue2Graph(style, lyrics string, seconds int, seed int64) map[string]any {
	if seconds <= 0 || seconds > 180 {
		seconds = 60
	}
	if seed <= 0 {
		seed = rand.Int64N(1 << 50)
	}
	return map[string]any{
		"1": map[string]any{"class_type": "CheckpointLoaderSimple", "inputs": map[string]any{
			"ckpt_name": yue2Ckpt(),
		}},
		"2": map[string]any{"class_type": "YuE2GenerateABC", "inputs": map[string]any{
			"clip": []any{"1", 1}, "style": style, "lyrics": lyrics, "seed": seed,
			"mode": "full", "max_abc_tokens": 8192, "temperature": 0.7, "top_p": 0.9,
			"top_k": 30, "repetition_penalty": 1.005, "penalty_window": 100,
		}},
		"3": map[string]any{"class_type": "YuE2GenerateMusic", "inputs": map[string]any{
			"clip": []any{"1", 1}, "style": style, "lyrics": lyrics, "abc": []any{"2", 0},
			"seed": seed, "mode": "full", "max_duration": seconds, "temperature": 1.0,
			"top_p": 0.95, "top_k": 100, "repetition_penalty": 1.2,
		}},
		"4": map[string]any{"class_type": "ConditioningZeroOut", "inputs": map[string]any{
			"conditioning": []any{"3", 0},
		}},
		"5": map[string]any{"class_type": "EmptyYuE2LatentAudio", "inputs": map[string]any{
			"seconds": []any{"3", 1}, "batch_size": 1,
		}},
		"6": map[string]any{"class_type": "KSampler", "inputs": map[string]any{
			"model": []any{"1", 0}, "positive": []any{"3", 0}, "negative": []any{"4", 0},
			"latent_image": []any{"5", 0}, "seed": seed, "steps": 32, "cfg": 1.0,
			"sampler_name": "dpm_2", "scheduler": "sgm_uniform", "denoise": 1.0,
		}},
		"7": map[string]any{"class_type": "VAEDecodeAudio", "inputs": map[string]any{
			"samples": []any{"6", 0}, "vae": []any{"1", 2},
		}},
		"8": map[string]any{"class_type": "SaveAudioMP3", "inputs": map[string]any{
			"audio": []any{"7", 0}, "filename_prefix": "reachyn_yue2",
			"quality": "V0",
		}},
	}
}

// GenerateLocal gera música 100% local via ComfyUI (YuE2 3B INT8) e devolve os bytes MP3.
func (c *Client) GenerateLocal(ctx context.Context, style, lyrics string, seconds int, seed int64) ([]byte, string, error) {
	if c.comfyURL == "" {
		return nil, "", fmt.Errorf("music local (yue2): motor local não configurado (COMFY_URL)")
	}
	grafo := yue2Graph(style, lyrics, seconds, seed)
	body, _ := json.Marshal(map[string]any{"prompt": grafo})
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.comfyURL+"/prompt", bytes.NewReader(body))
	if err != nil {
		return nil, "", err
	}
	req.Header.Set("Content-Type", "application/json")
	resp, err := comfyMusicHTTP.Do(req)
	if err != nil {
		return nil, "", fmt.Errorf("music local (yue2): %w", err)
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 400))
		return nil, "", fmt.Errorf("music local (yue2): http %d: %s", resp.StatusCode, strings.TrimSpace(string(b)))
	}
	var queued struct {
		PromptID string `json:"prompt_id"`
	}
	if err := json.NewDecoder(resp.Body).Decode(&queued); err != nil || queued.PromptID == "" {
		return nil, "", fmt.Errorf("music local (yue2): prompt_id ausente")
	}

	// Poll /history/{id} até o arquivo MP3 ficar pronto
	ticker := time.NewTicker(3 * time.Second)
	defer ticker.Stop()
	for {
		select {
		case <-ctx.Done():
			return nil, "", ctx.Err()
		case <-ticker.C:
			hreq, _ := http.NewRequestWithContext(ctx, http.MethodGet, c.comfyURL+"/history/"+queued.PromptID, nil)
			hresp, err := comfyMusicHTTP.Do(hreq)
			if err != nil {
				continue
			}
			var hist map[string]struct {
				Outputs map[string]struct {
					Audio []struct {
						Filename  string `json:"filename"`
						Subfolder string `json:"subfolder"`
						Type      string `json:"type"`
					} `json:"audio"`
				} `json:"outputs"`
			}
			_ = json.NewDecoder(hresp.Body).Decode(&hist)
			hresp.Body.Close()

			entry, ok := hist[queued.PromptID]
			if !ok {
				continue
			}
			for _, out := range entry.Outputs {
				if len(out.Audio) == 0 {
					continue
				}
				a := out.Audio[0]
				q := url.Values{"filename": {a.Filename}, "subfolder": {a.Subfolder}, "type": {a.Type}}
				dreq, _ := http.NewRequestWithContext(ctx, http.MethodGet, c.comfyURL+"/view?"+q.Encode(), nil)
				dresp, err := comfyMusicHTTP.Do(dreq)
				if err != nil {
					return nil, "", err
				}
				defer dresp.Body.Close()
				data, err := io.ReadAll(io.LimitReader(dresp.Body, 50<<20))
				if err != nil || len(data) == 0 {
					return nil, "", fmt.Errorf("music local (yue2): áudio vazio")
				}
				return data, "audio/mpeg", nil
			}
		}
	}
}
