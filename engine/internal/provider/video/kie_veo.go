// kie_veo.go — Veo 3.1 via KIE.ai (API própria /api/v1/veo, FORA do jobs/createTask do market).
// Mesmo resultado do VeoGoogle (vídeo premium COM ÁUDIO nativo) por ~25% do custo direto
// (veo3_fast 720p ≈ US$0,30 vs US$1,20 no Google). generate → poll record-info (successFlag).
// A URL retornada é pública (tempfile) — sem header de auth pro download (diferente do Google).
// White-label: erros nunca citam "KIE" (mascarados a jusante; logs server-side podem detalhar).
package video

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"time"
)

const kieVeoBase = "https://api.kie.ai/api/v1/veo"

// aspectVeoKie — a API do Veo na KIE só aceita 16:9 | 9:16 | Auto.
func aspectVeoKie(aspect string) string {
	switch aspect {
	case "16:9":
		return "16:9"
	case "9:16", "":
		return "9:16"
	default:
		return "Auto"
	}
}

// VeoKie — gera UM vídeo premium (com áudio) via KIE veo3_fast 720p/8s. Retorna a URL pública.
func (c *Client) VeoKie(ctx context.Context, prompt, aspect string) (string, error) {
	if c.kieKey == "" {
		return "", fmt.Errorf("veo indisponível")
	}
	body, _ := json.Marshal(map[string]any{
		"prompt":         prompt,
		"model":          "veo3_fast",
		"generationType": "TEXT_2_VIDEO",
		"aspect_ratio":   aspectVeoKie(aspect),
		"resolution":     "720p",
		"duration":       8,
	})
	req, _ := http.NewRequestWithContext(ctx, http.MethodPost, kieVeoBase+"/generate", bytes.NewReader(body))
	req.Header.Set("Authorization", "Bearer "+c.kieKey)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.http.Do(req)
	if err != nil {
		return "", err
	}
	raw, _ := io.ReadAll(resp.Body)
	resp.Body.Close()
	var started struct {
		Code int    `json:"code"`
		Msg  string `json:"msg"`
		Data struct {
			TaskID string `json:"taskId"`
		} `json:"data"`
	}
	if derr := json.Unmarshal(raw, &started); derr != nil {
		return "", derr
	}
	if started.Data.TaskID == "" {
		// Log real server-side (contrato mudou/conta sem acesso); erro genérico pro caller.
		log.Printf("veo(agregador): task não iniciada (http %d, code %d): %.300s", resp.StatusCode, started.Code, string(raw))
		return "", fmt.Errorf("veo: operação não iniciada")
	}

	// Poll até successFlag != 0 (0=processando, 1=ok, 2/3=falha). ~11 min de teto (igual ao Google).
	const interval = 10 * time.Second
	const maxPolls = 66
	for i := 0; i < maxPolls; i++ {
		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(interval):
		}
		greq, _ := http.NewRequestWithContext(ctx, http.MethodGet, kieVeoBase+"/record-info?taskId="+started.Data.TaskID, nil)
		greq.Header.Set("Authorization", "Bearer "+c.kieKey)
		gresp, gerr := c.http.Do(greq)
		if gerr != nil {
			continue // transitório: tenta no próximo ciclo
		}
		graw, _ := io.ReadAll(gresp.Body)
		gresp.Body.Close()
		var st struct {
			Data struct {
				SuccessFlag  int     `json:"successFlag"`
				ErrorMessage *string `json:"errorMessage"`
				Response     struct {
					ResultURLs     []string `json:"resultUrls"`
					FullResultURLs []string `json:"fullResultUrls"`
				} `json:"response"`
			} `json:"data"`
		}
		if derr := json.Unmarshal(graw, &st); derr != nil {
			continue
		}
		switch st.Data.SuccessFlag {
		case 0:
			continue // processando
		case 1:
			urls := st.Data.Response.FullResultURLs
			if len(urls) == 0 {
				urls = st.Data.Response.ResultURLs
			}
			if len(urls) == 0 || urls[0] == "" {
				return "", fmt.Errorf("veo: resposta sem vídeo")
			}
			return urls[0], nil
		default: // 2/3 = falha
			msg := ""
			if st.Data.ErrorMessage != nil {
				msg = *st.Data.ErrorMessage
			}
			log.Printf("veo(agregador): geração falhou (flag %d): %.200s", st.Data.SuccessFlag, msg)
			return "", fmt.Errorf("veo: geração falhou")
		}
	}
	return "", fmt.Errorf("veo: tempo esgotado")
}

// VeoPremium — roteia o vídeo premium: KIE primeiro (custo ~25% do direto), fallback Google.
// Assinatura compatível com o caller do VeoGoogle: (url, headers de download, err) — a URL da
// KIE é pública, então headers nil.
func (c *Client) VeoPremium(ctx context.Context, prompt, aspect string) (string, map[string]string, error) {
	if c.kieKey != "" {
		url, err := c.VeoKie(ctx, prompt, aspect)
		if err == nil && url != "" {
			return url, nil, nil
		}
		log.Printf("veo: agregador indisponível (%v) — caindo pro provedor direto", err)
	}
	return c.VeoGoogle(ctx, prompt, aspect, "")
}
