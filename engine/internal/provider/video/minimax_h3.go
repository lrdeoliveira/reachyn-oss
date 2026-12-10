// minimax_h3.go — VÍDEO MiniMax-H3 pela API v2 (assíncrona), conta paga. Contrato lido em 2026-12-07:
//
//	criar:    POST /v2/video_generation              https://platform.minimax.io/docs/api-reference/video-generation-v2-create.md
//	consultar: GET /v2/query/video_generation/{id}   https://platform.minimax.io/docs/api-reference/video-generation-v2-query.md
//
// Diferenças em relação ao Hailuo (minimax.go, /v1/video_generation): corpo com `content[]`
// multimodal (text + image_url com role), resolução 480P/768P/2K, duração 4–15 s, proporção
// `ratio`, e a consulta já devolve `content.url` (sem o passo /files/retrieve). Status:
// queued | running | succeeded | failed | cancelled. Erro HTTP = {"type":"error","error":{...}}.
//
// Regras do contrato que moldam o código:
//   - t2v exige ratio concreto (21:9, 16:9, 4:3, 1:1, 3:4, 9:16) — "adaptive" só vale com imagem;
//   - i2v (role first_frame): a proporção segue a imagem; ratio é ignorado/adaptive;
//   - H3-Highspeed/Lite/Max*/NC não têm 2K; Max e Max-Turbo não têm 4 s (mínimo 5);
//   - generate_audio default true — o Reachyn monta o áudio depois, então pedimos clipe MUDO.
//
// ⚠️ Plano: o token plan de assinatura recusou o vídeo H3 com "2068: plan tier does not support this
// model" (2026-12-05). Numa chave pay-as-you-go deve valer; NÃO foi testado de verdade (sem geração
// paga nesta etapa) — por isso o modelo do console nasce desligado.
package video

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

// IsMinimaxH3Video — o provider_model_id é um modelo de VÍDEO H3 (não o H3-Image)?
func IsMinimaxH3Video(model string) bool {
	m := strings.TrimSpace(model)
	return strings.HasPrefix(m, "MiniMax-H3") && !strings.HasPrefix(m, "MiniMax-H3-Image")
}

var h3VideoRatios = map[string]bool{"21:9": true, "16:9": true, "4:3": true, "1:1": true, "3:4": true, "9:16": true}

// h3Ratio — proporção interna → ratio aceito pelo vídeo H3 (4:5 e afins caem no retrato mais próximo).
func h3Ratio(aspect string) string {
	a := strings.TrimSpace(aspect)
	if h3VideoRatios[a] {
		return a
	}
	if a == "4:5" || a == "2:3" {
		return "3:4"
	}
	return "16:9"
}

// H3Video — gera o clipe (async: criar → consultar até succeeded) e devolve a URL do mp4 (com prazo
// de validade: o caller persiste). firstFrame != "" = i2v. resolution "480P"|"768P"|"2K".
// lastFrame != "" (só com firstFrame) = o clipe TERMINA nesse quadro: content ganha uma 2ª imagem com
// role "last_frame" (doc v2: um text + duas imagens first_frame/last_frame; não se mistura com
// reference_*). Sem firstFrame o quadro final é ignorado — a API não tem "só último quadro".
func (c *MinimaxVideoClient) H3Video(ctx context.Context, model, prompt, duration, aspect, resolution, firstFrame, lastFrame string) (string, error) {
	if c.key == "" {
		return "", gerr.Configf("geração de vídeo indisponível: provedor sem chave configurada")
	}
	if model == "" {
		model = "MiniMax-H3"
	}
	if !IsMinimaxH3Video(model) {
		return "", gerr.Configf("modelo de vídeo não suportado")
	}
	d, err := strconv.Atoi(strings.TrimSpace(duration))
	if err != nil || d == 0 {
		d = 5
	}
	minD := 4
	if model == "MiniMax-H3-Max" || model == "MiniMax-H3-Max-Turbo" {
		minD = 5
	}
	if d < minD {
		d = minD
	}
	if d > 15 {
		d = 15
	}
	if resolution == "" {
		resolution = "768P"
	}
	if resolution == "2K" && model != "MiniMax-H3" && model != "MiniMax-H3-MG" {
		resolution = "768P" // os demais não têm 2K (doc)
	}
	content := []map[string]any{{"type": "text", "text": prompt}}
	ratio := h3Ratio(aspect)
	if firstFrame != "" {
		content = append(content, map[string]any{"type": "image_url", "image_url": map[string]string{"url": firstFrame}, "role": "first_frame"})
		ratio = "adaptive" // i2v: a proporção vem da imagem
		if lastFrame != "" {
			content = append(content, map[string]any{"type": "image_url", "image_url": map[string]string{"url": lastFrame}, "role": "last_frame"})
		}
	}
	taskID, err := c.h3Submit(ctx, map[string]any{
		"model":          model,
		"content":        content,
		"resolution":     resolution,
		"duration":       d,
		"ratio":          ratio,
		"generate_audio": false,
	})
	if err != nil {
		return "", err
	}
	// Pedido aceito e cobrado: falha daqui em diante não pode virar reenvio.
	url, err := c.h3Poll(ctx, taskID, 110, c.pollEvery) // ~11 min; um 2K de 5 s levou ~7 min na doc

	return url, gerr.Accepted(err)
}

var h3CodeRe = regexp.MustCompile(`\((\d{3,5})\)\s*$`)

var (
	h3QuotaCodes = map[string]bool{"1008": true, "2053": true, "2067": true, "2068": true, "2056": true}
	h3ModerCodes = map[string]bool{"1026": true, "1027": true}
)

func h3Classify(status int, code string, err error) error {
	switch {
	case h3QuotaCodes[code] || status == http.StatusPaymentRequired || gerr.IsQuotaBody(status, err.Error()):
		return gerr.WrapQuota(err)
	case h3ModerCodes[code] || status == http.StatusUnprocessableEntity:
		return gerr.WrapConfig("conteúdo recusado pela moderação do provedor de mídia", err)
	case status == http.StatusBadRequest:
		return gerr.WrapConfig("pedido de vídeo recusado pelo provedor de mídia (parâmetros inválidos)", err)
	case status == http.StatusUnauthorized:
		return gerr.WrapConfig("credencial do provedor de mídia inválida", err)
	}
	return err
}

// h3HTTPError — corpo de erro OpenAI-style → erro classificado.
func h3HTTPError(what string, status int, body []byte) error {
	var e struct {
		Error struct {
			Message string `json:"message"`
		} `json:"error"`
	}
	_ = json.Unmarshal(body, &e)
	msg := e.Error.Message
	if msg == "" {
		msg = string(body)
		if len(msg) > 300 {
			msg = msg[:300]
		}
	}
	code := ""
	if m := h3CodeRe.FindStringSubmatch(msg); m != nil {
		code = m[1]
	}
	return h3Classify(status, code, fmt.Errorf("vídeo %s http %d: %s", what, status, msg))
}

func (c *MinimaxVideoClient) h3Submit(ctx context.Context, body map[string]any) (string, error) {
	raw, _ := json.Marshal(body)
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.base+"/v2/video_generation", bytes.NewReader(raw))
	if err != nil {
		return "", err
	}
	req.Header.Set("Authorization", "Bearer "+c.key)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.http.Do(req)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()
	b, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if resp.StatusCode != http.StatusOK {
		return "", h3HTTPError("createTask", resp.StatusCode, b)
	}
	var s struct {
		TaskID string `json:"task_id"`
	}
	if err := json.Unmarshal(b, &s); err != nil || s.TaskID == "" {
		return "", fmt.Errorf("vídeo: createTask sem task_id")
	}
	return s.TaskID, nil
}

type h3Task struct {
	Status string `json:"status"`
	Error  *struct {
		Code    string `json:"code"`
		Message string `json:"message"`
	} `json:"error"`
	Content struct {
		URL string `json:"url"`
	} `json:"content"`
}

// h3Poll — consulta até estado final. A resposta pode vir aninhada ({"task":{…}}, default) ou
// achatada (response_format=flat); aceitamos as duas.
func (c *MinimaxVideoClient) h3Poll(ctx context.Context, taskID string, maxPolls int, interval time.Duration) (string, error) {
	url := c.base + "/v2/query/video_generation/" + taskID
	for i := 0; i < maxPolls; i++ {
		req, _ := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
		req.Header.Set("Authorization", "Bearer "+c.key)
		if resp, err := c.http.Do(req); err == nil {
			b, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
			resp.Body.Close()
			if resp.StatusCode == http.StatusOK {
				var w struct {
					Task *h3Task `json:"task"`
					h3Task
				}
				if json.Unmarshal(b, &w) == nil {
					t := w.Task
					if t == nil {
						t = &w.h3Task
					}
					switch t.Status {
					case "succeeded":
						if t.Content.URL == "" {
							return "", fmt.Errorf("vídeo: succeeded sem content.url")
						}
						return t.Content.URL, nil
					case "failed", "cancelled":
						msg, code := "geração falhou", ""
						if t.Error != nil {
							msg, code = t.Error.Message, t.Error.Code
						}
						return "", h3Classify(0, code, fmt.Errorf("vídeo: %s (%s) %s", t.Status, code, msg))
					}
				}
			} else if resp.StatusCode >= 400 && resp.StatusCode < 500 && resp.StatusCode != http.StatusTooManyRequests {
				return "", h3HTTPError("query", resp.StatusCode, b) // 4xx na consulta não passa sozinho
			}
		}
		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(interval):
		}
	}
	return "", fmt.Errorf("vídeo: timeout após %d polls", maxPolls)
}
