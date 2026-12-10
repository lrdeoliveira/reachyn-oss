// google.go — provedor de imagem (gemini-2.5-flash-image / Nano Banana) via API do Google Gemini.
// Retorna os BYTES da imagem decodificados em base64 e sua extensão real ("jpg" ou "png").
// O caller persiste diretamente no Scality via media.PersistBytes.
package image

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"strings"
	"time"
)

const (
	googleImageDefaultModel = "gemini-2.5-flash-image"
	googleImageBase         = "https://generativelanguage.googleapis.com/v1beta"
	googleAuthHeader        = "x-goog-api-key"
)

func clipBody(b []byte) string {
	const n = 300
	if len(b) > n {
		return string(b[:n])
	}
	return string(b)
}

// PingGoogle — valida a chave do Google (Gemini) SEM gerar imagem: GET no modelo.
func (c *Client) PingGoogle(ctx context.Context) error {
	if c.googleKey == "" {
		return fmt.Errorf("sem chave google")
	}
	req, _ := http.NewRequestWithContext(ctx, http.MethodGet, fmt.Sprintf("%s/models/%s", googleImageBase, googleImageDefaultModel), nil)
	req.Header.Set(googleAuthHeader, c.googleKey)
	resp, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 200))
		return fmt.Errorf("google image http %d: %s", resp.StatusCode, string(b))
	}
	return nil
}

// googleAspects — proporções que a API aceita em imageConfig.aspectRatio (documentação oficial,
// lida em 2026-12-09). Fora desta lista o campo não vai e vale o padrão do provedor.
var googleAspects = map[string]bool{
	"1:1": true, "2:3": true, "3:2": true, "3:4": true, "4:3": true,
	"4:5": true, "5:4": true, "9:16": true, "16:9": true, "21:9": true,
}

// googleGenConfig — configuração da geração. A proporção vai em imageConfig: só pedir no texto
// do prompt não basta quando há imagem de referência — a saída copia o formato da referência
// (medido em 2026-12-09: pedido 4:3 com uma base em retrato devolveu 864×1184).
func googleGenConfig(aspect string) map[string]any {
	cfg := map[string]any{"responseModalities": []string{"IMAGE"}}
	if a := strings.TrimSpace(aspect); googleAspects[a] {
		cfg["imageConfig"] = map[string]any{"aspectRatio": a}
	}

	return cfg
}

// GoogleImage — gera uma imagem via API oficial do Google Gemini (Nano Banana / gemini-2.5-flash-image).
// Suporta text-to-image e multimodal / multi-ref (quando refURLs são passadas).
// Retorna os BYTES da imagem + extensão ("jpg" ou "png").
func (c *Client) GoogleImage(ctx context.Context, model, prompt, aspect, style string, refURLs []string) ([]byte, string, error) {
	if c.googleKey == "" {
		return nil, "", fmt.Errorf("google image: api key não configurada")
	}

	model = strings.TrimSpace(model)
	if model == "" || model == "google" || model == "nano-banana" || model == "nano2" || model == "gemini-image" {
		model = googleImageDefaultModel
	}

	if style != "" {
		prompt = StyledPrompt(prompt, style)
	}

	if aspect != "" {
		prompt = fmt.Sprintf("Aspect ratio %s. %s", aspect, prompt)
	}

	var parts []map[string]any

	// Anexa referências visuais se fornecidas (i2i / ancoragem)
	for i, refURL := range refURLs {
		if i >= 3 {
			break // teto de 3 referências para não estourar payload
		}
		refURL = strings.TrimSpace(refURL)
		if refURL == "" {
			continue
		}
		dlCtx, cancel := context.WithTimeout(ctx, 10*time.Second)
		dlReq, err := http.NewRequestWithContext(dlCtx, http.MethodGet, refURL, nil)
		if err != nil {
			cancel()
			continue
		}
		dlResp, err := c.http.Do(dlReq)
		if err != nil {
			cancel()
			continue
		}
		data, rerr := io.ReadAll(io.LimitReader(dlResp.Body, 15<<20))
		dlResp.Body.Close()
		cancel()
		if rerr != nil || len(data) == 0 {
			continue
		}
		mime := http.DetectContentType(data)
		if !strings.HasPrefix(mime, "image/") {
			mime = "image/jpeg"
		}
		parts = append(parts, map[string]any{
			"inlineData": map[string]string{
				"mimeType": mime,
				"data":     base64.StdEncoding.EncodeToString(data),
			},
		})
	}

	parts = append(parts, map[string]any{
		"text": prompt,
	})

	reqBody := map[string]any{
		"contents": []map[string]any{
			{
				"role":  "user",
				"parts": parts,
			},
		},
		"generationConfig": googleGenConfig(aspect),
	}

	raw, err := json.Marshal(reqBody)
	if err != nil {
		return nil, "", err
	}

	apiURL := fmt.Sprintf("%s/models/%s:generateContent", googleImageBase, model)
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, apiURL, bytes.NewReader(raw))
	if err != nil {
		return nil, "", err
	}
	req.Header.Set(googleAuthHeader, c.googleKey)
	req.Header.Set("Content-Type", "application/json")

	resp, err := c.http.Do(req)
	if err != nil {
		return nil, "", err
	}
	defer resp.Body.Close()

	body, err := io.ReadAll(resp.Body)
	if err != nil {
		return nil, "", err
	}

	if resp.StatusCode != http.StatusOK {
		log.Printf("google image: erro status %d: %s", resp.StatusCode, clipBody(body))
		return nil, "", fmt.Errorf("google image: erro http %d", resp.StatusCode)
	}

	var result struct {
		Candidates []struct {
			Content struct {
				Parts []struct {
					Text       string `json:"text"`
					InlineData *struct {
						MimeType string `json:"mimeType"`
						Data     string `json:"data"`
					} `json:"inlineData"`
				} `json:"parts"`
			} `json:"content"`
		} `json:"candidates"`
		Error *struct {
			Message string `json:"message"`
		} `json:"error"`
	}

	if err := json.Unmarshal(body, &result); err != nil {
		return nil, "", fmt.Errorf("google image: parse falhou: %w", err)
	}

	if result.Error != nil && result.Error.Message != "" {
		return nil, "", fmt.Errorf("google image: %s", result.Error.Message)
	}

	for _, cand := range result.Candidates {
		for _, p := range cand.Content.Parts {
			if p.InlineData != nil && p.InlineData.Data != "" {
				imgBytes, err := base64.StdEncoding.DecodeString(p.InlineData.Data)
				if err != nil {
					return nil, "", fmt.Errorf("google image: base64 inválido: %w", err)
				}
				ext := "jpg"
				if strings.Contains(strings.ToLower(p.InlineData.MimeType), "png") {
					ext = "png"
				}
				return imgBytes, ext, nil
			}
		}
	}

	return nil, "", fmt.Errorf("google image: nenhum dado de imagem retornado pelo modelo")
}
