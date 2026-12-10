// heygen.go — geração de VÍDEO e LIP SYNC via API HTTP v3 do HeyGen (api.heygen.com).
// Cobre dois papéis:
//   - Cena t2v / i2v via HeyGen Video 1 (POST /v3/models/videos)
//   - Fala sincronizada / Lip Sync e talking photo via HeyGen Videos (POST /v3/videos)
//
// White-label (#6): erros não citam o provedor.
package video

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strings"
	"time"
)

const heygenBase = "https://api.heygen.com"

// WithHeygen — habilita o HeyGen como provedor de vídeo. Chave vazia = desligado.
func (c *Client) WithHeygen(key string) *Client {
	c.heygenKey = strings.TrimSpace(key)
	if c.heygenHTTP == nil {
		c.heygenHTTP = &http.Client{Timeout: 120 * time.Second}
	}
	return c
}

// HasHeygen — a chave do HeyGen está configurada?
func (c *Client) HasHeygen() bool {
	return c.heygenKey != ""
}

// PingHeygen valida a chave sem gastar créditos, consultando o perfil e carteira do usuário (GET /v3/users/me).
func (c *Client) PingHeygen(ctx context.Context) error {
	if c.heygenKey == "" {
		return fmt.Errorf("vídeo: sem chave configurada")
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, heygenBase+"/v3/users/me", nil)
	if err != nil {
		return err
	}
	req.Header.Set("X-Api-Key", c.heygenKey)
	req.Header.Set("Accept", "application/json")

	resp, err := c.heygenHTTP.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return fmt.Errorf("vídeo: autenticação inválida (http %d: %s)", resp.StatusCode, string(b))
	}
	return nil
}

// HeygenVideo — gera 1 clipe (t2v ou i2v) usando o HeyGen Video 1 (/v3/models/videos).
func (c *Client) HeygenVideo(ctx context.Context, model, prompt, aspect, duration string, imageURLs []string) (string, error) {
	if c.heygenKey == "" {
		return "", fmt.Errorf("vídeo: motor não configurado")
	}

	// Se o modelo escolhido for especificamente avatar/lip-sync e houver imagem
	if strings.Contains(model, "avatar") && len(imageURLs) > 0 && strings.TrimSpace(imageURLs[0]) != "" {
		return c.HeygenLipSync(ctx, model, imageURLs[0], "")
	}

	mode := "text_to_video"
	body := map[string]any{
		"model":        "heygen-video-1",
		"prompt":       prompt,
		"aspect_ratio": mapAspectHeygen(aspect),
		"resolution":   "768p",
	}

	var firstFrame string
	for _, u := range imageURLs {
		if s := strings.TrimSpace(u); s != "" {
			firstFrame = s
			break
		}
	}

	if firstFrame != "" {
		mode = "image_to_video"
		body["input"] = map[string]any{
			"first_frame_url": firstFrame,
		}
	}
	body["mode"] = mode

	taskID, err := c.heygenSubmitModelVideo(ctx, body)
	if err != nil {
		return "", err
	}

	return c.heygenPollModelVideo(ctx, taskID, 150, 4*time.Second)
}

// HeygenLipSync — clipe com a boca sincronizada com a fala (imagem + áudio) via HeyGen Videos (POST /v3/videos).
func (c *Client) HeygenLipSync(ctx context.Context, model, imageURL, audioURL string) (string, error) {
	if c.heygenKey == "" {
		return "", fmt.Errorf("vídeo: motor não configurado")
	}
	if strings.TrimSpace(imageURL) == "" {
		return "", fmt.Errorf("vídeo: fala sincronizada exige imagem")
	}

	body := map[string]any{
		"type": "image",
		"image": map[string]any{
			"type": "url",
			"url":  imageURL,
		},
	}

	if strings.TrimSpace(audioURL) != "" {
		body["audio_url"] = audioURL
	}

	taskID, err := c.heygenSubmitVideo(ctx, body)
	if err != nil {
		return "", err
	}

	return c.heygenPollVideo(ctx, taskID, 150, 4*time.Second)
}

func (c *Client) heygenSubmitModelVideo(ctx context.Context, body map[string]any) (string, error) {
	raw, err := json.Marshal(body)
	if err != nil {
		return "", err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, heygenBase+"/v3/models/videos", bytes.NewReader(raw))
	if err != nil {
		return "", err
	}
	req.Header.Set("X-Api-Key", c.heygenKey)
	req.Header.Set("Content-Type", "application/json")

	resp, err := c.heygenHTTP.Do(req)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()

	if resp.StatusCode >= 400 {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return "", fmt.Errorf("vídeo: envio http %d: %s", resp.StatusCode, string(b))
	}

	var d heygenResp
	if err := json.NewDecoder(resp.Body).Decode(&d); err != nil {
		return "", err
	}

	id := d.Data.VideoID
	if id == "" {
		id = d.Data.ID
	}
	if id == "" {
		return "", fmt.Errorf("vídeo: envio sem identificador de tarefa")
	}

	return id, nil
}

func (c *Client) heygenPollModelVideo(ctx context.Context, videoID string, maxPolls int, interval time.Duration) (string, error) {
	url := heygenBase + "/v3/models/videos/" + videoID
	for i := 0; i < maxPolls; i++ {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
		if err == nil {
			req.Header.Set("X-Api-Key", c.heygenKey)
			if resp, err := c.heygenHTTP.Do(req); err == nil {
				var d heygenStatusResp
				dErr := json.NewDecoder(resp.Body).Decode(&d)
				resp.Body.Close()
				if dErr == nil {
					switch strings.ToLower(d.Data.Status) {
					case "completed":
						if u := strings.TrimSpace(d.Data.VideoURL); u != "" {
							return u, nil
						}
						if u := strings.TrimSpace(d.Data.URL); u != "" {
							return u, nil
						}
						return "", fmt.Errorf("vídeo: concluído sem resultado")
					case "failed", "cancelled", "error":
						msg := d.Data.FailureMessage
						if msg == "" {
							msg = d.Data.FailureCode
						}
						if msg == "" {
							msg = "geração falhou"
						}
						return "", fmt.Errorf("vídeo: %s", msg)
					}
				}
			}
		}

		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(interval):
		}
	}

	return "", fmt.Errorf("vídeo: tempo esgotado após %d verificações", maxPolls)
}

func (c *Client) heygenSubmitVideo(ctx context.Context, body map[string]any) (string, error) {
	raw, err := json.Marshal(body)
	if err != nil {
		return "", err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, heygenBase+"/v3/videos", bytes.NewReader(raw))
	if err != nil {
		return "", err
	}
	req.Header.Set("X-Api-Key", c.heygenKey)
	req.Header.Set("Content-Type", "application/json")

	resp, err := c.heygenHTTP.Do(req)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()

	if resp.StatusCode >= 400 {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return "", fmt.Errorf("vídeo: envio http %d: %s", resp.StatusCode, string(b))
	}

	var d heygenResp
	if err := json.NewDecoder(resp.Body).Decode(&d); err != nil {
		return "", err
	}

	id := d.Data.VideoID
	if id == "" {
		id = d.Data.ID
	}
	if id == "" {
		return "", fmt.Errorf("vídeo: envio sem identificador de tarefa")
	}

	return id, nil
}

func (c *Client) heygenPollVideo(ctx context.Context, videoID string, maxPolls int, interval time.Duration) (string, error) {
	url := heygenBase + "/v3/videos/" + videoID
	for i := 0; i < maxPolls; i++ {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
		if err == nil {
			req.Header.Set("X-Api-Key", c.heygenKey)
			if resp, err := c.heygenHTTP.Do(req); err == nil {
				var d heygenStatusResp
				dErr := json.NewDecoder(resp.Body).Decode(&d)
				resp.Body.Close()
				if dErr == nil {
					switch strings.ToLower(d.Data.Status) {
					case "completed":
						if u := strings.TrimSpace(d.Data.VideoURL); u != "" {
							return u, nil
						}
						if u := strings.TrimSpace(d.Data.URL); u != "" {
							return u, nil
						}
						return "", fmt.Errorf("vídeo: concluído sem resultado")
					case "failed", "cancelled", "error":
						msg := d.Data.FailureMessage
						if msg == "" {
							msg = d.Data.FailureCode
						}
						if msg == "" {
							msg = "geração falhou"
						}
						return "", fmt.Errorf("vídeo: %s", msg)
					}
				}
			}
		}

		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(interval):
		}
	}

	return "", fmt.Errorf("vídeo: tempo esgotado após %d verificações", maxPolls)
}

type heygenResp struct {
	Data struct {
		VideoID string `json:"video_id"`
		ID      string `json:"id"`
		Status  string `json:"status"`
	} `json:"data"`
	Error struct {
		Code    string `json:"code"`
		Message string `json:"message"`
	} `json:"error"`
}

type heygenStatusResp struct {
	Data struct {
		Status         string `json:"status"`
		VideoURL       string `json:"video_url"`
		URL            string `json:"url"`
		FailureCode    string `json:"failure_code"`
		FailureMessage string `json:"failure_message"`
	} `json:"data"`
}

func mapAspectHeygen(aspect string) string {
	switch aspect {
	case "16:9":
		return "16:9"
	case "9:16":
		return "9:16"
	default:
		return "9:16"
	}
}
