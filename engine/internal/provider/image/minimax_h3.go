// minimax_h3.go — imagem MiniMax H3 pela API OFICIAL (conta paga, chave MINIMAX_API_KEY), em vez da
// CLI mmx (assinatura pessoal). Contrato (lido em 2026-12-07):
//
//	texto→imagem: POST /v1/images/generations  https://platform.minimax.io/docs/api-reference/image-generation-h3-generations.md
//	edição/ref.:  POST /v1/images/edits        https://platform.minimax.io/docs/api-reference/image-generation-h3-edits.md
//	guia:         https://platform.minimax.io/docs/guides/image-generation.md
//
// Modelos: MiniMax-H3-Image e MiniMax-H3-Image-Highspeed (mesmos parâmetros e limites). O endpoint
// antigo /v1/image_generation (image-01, ver minimax.go) NÃO aceita o H3 ("unsupported model").
//
// Pontos do contrato que moldam este código:
//   - Proporção: aspect_ratio "X:Y" (inteiros 1..300, razão entre 1:3 e 3:1) + area 1K|2K|4K (default
//     4K!). Usamos area 2K — mesma régua do adapter mmx-h3-image do bridge (2K · formato livre).
//     `size` NÃO vai junto: com size=WxH, aspect_ratio/area dão 400.
//   - Referência (Âncora): endpoint /edits com images[].image_url (1 a 16; URL pública, mm_file:// ou
//     data URI). As imagens viram "image 1", "image 2"… no texto, na ordem enviada.
//   - O servidor espera até 600 s e o endpoint NÃO é idempotente: com timeout/queda do cliente ele
//     termina e COBRA mesmo assim, e um retry gera e cobra de novo. Por isso o client é de 620 s e
//     este código NUNCA retenta sozinho.
//   - HTTP 200 pode trazer data[].error por imagem (moderação 1026/1027 etc.): checar sempre.
//   - Erros HTTP vêm como {"type":"error","error":{"type","message","http_code"}} e o código interno
//     fica entre parênteses no fim da message: "insufficient balance (1008)".
//
// White-label: as mensagens públicas (gerr) não citam o provedor; o texto cru do provedor segue no
// Unwrap para o log interno.
package image

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
	"net/http"
)

const (
	minimaxAPIBase = "https://api.minimax.io"

	// MinimaxH3Model / MinimaxH3Highspeed — os dois valores aceitos em `model` (enum da doc).
	MinimaxH3Model     = "MiniMax-H3-Image"
	MinimaxH3Highspeed = "MiniMax-H3-Image-Highspeed"

	// minimaxH3Timeout — a doc manda "client timeout of at least 600 seconds".
	minimaxH3Timeout = 620 * time.Second

	// minimaxH3MaxPrompt — teto da doc (32000 caracteres Unicode).
	minimaxH3MaxPrompt = 32000

	// minimaxH3MaxRefs — a doc aceita 1 a 16 imagens de referência no /edits.
	minimaxH3MaxRefs = 16

	// minimaxQualityBoost — sinais de nitidez/lente/luz/textura anexados a TODA imagem MiniMax
	// (mmx e H3). Ver a justificativa em CliImage (clibridge.go).
	minimaxQualityBoost = " Ultra-detailed, tack-sharp focus, shallow depth of field, motivated cinematic lighting, subtle 35mm film grain."
)

// IsMinimaxH3Image — o provider_model_id é um modelo H3 Image (e portanto vai pelo
// /v1/images/generations, não pelo image-01)?
func IsMinimaxH3Image(model string) bool {
	return strings.HasPrefix(strings.TrimSpace(model), MinimaxH3Model)
}

// aspectH3 — normaliza o aspecto interno para o aspect_ratio do H3. Diferente do image-01, o H3
// aceita QUALQUER X:Y entre 1:3 e 3:1 (4:5 e 21:9 saem de verdade); valor fora disso cai em 1:1.
func aspectH3(aspect string) string {
	parts := strings.Split(strings.TrimSpace(aspect), ":")
	if len(parts) != 2 {
		return "1:1"
	}
	x, ex := strconv.Atoi(parts[0])
	y, ey := strconv.Atoi(parts[1])
	if ex != nil || ey != nil || x < 1 || y < 1 || x > 300 || y > 300 {
		return "1:1"
	}
	if x > 3*y || y > 3*x { // fora de [1:3, 3:1]
		return "1:1"
	}
	return fmt.Sprintf("%d:%d", x, y)
}

// MinimaxH3Image — gera (t2i) ou edita/ancora (com refURLs) pelo MiniMax-H3-Image via API. `model`
// vazio = MiniMax-H3-Image. Retorna a URL (efêmera) da imagem; o caller persiste no S3.
func (c *Client) MinimaxH3Image(ctx context.Context, model, prompt, aspect, style string, refURLs []string) (string, error) {
	if c.minimaxKey == "" {
		return "", gerr.Configf("geração de imagem indisponível: provedor sem chave configurada")
	}
	model = strings.TrimSpace(model)
	if model == "" {
		model = MinimaxH3Model
	}
	if model != MinimaxH3Model && model != MinimaxH3Highspeed {
		return "", gerr.Configf("modelo de imagem não suportado")
	}
	// Mesma limpeza do mmx: tira a frase que a moderação da MiniMax rejeita e o boilerplate de lote.
	prompt = sanitizeForMinimax(prompt)
	prompt = StyledPrompt(prompt, style) + minimaxQualityBoost
	if r := []rune(prompt); len(r) > minimaxH3MaxPrompt {
		prompt = string(r[:minimaxH3MaxPrompt])
	}

	body := map[string]any{
		"model":           model,
		"prompt":          prompt,
		"aspect_ratio":    aspectH3(aspect),
		"area":            "2K",
		"n":               1,
		"response_format": "url",
	}
	path := "/v1/images/generations"
	if len(refURLs) > 0 {
		if len(refURLs) > minimaxH3MaxRefs {
			refURLs = refURLs[:minimaxH3MaxRefs]
		}
		imgs := make([]map[string]string, 0, len(refURLs))
		for _, u := range refURLs {
			imgs = append(imgs, map[string]string{"image_url": u})
		}
		body["images"] = imgs
		path = "/v1/images/edits"
	}
	raw, _ := json.Marshal(body)

	base := strings.TrimRight(c.minimaxBase, "/")
	if base == "" {
		base = minimaxAPIBase
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, base+path, bytes.NewReader(raw))
	if err != nil {
		return "", err
	}
	req.Header.Set("Authorization", "Bearer "+c.minimaxKey)
	req.Header.Set("Content-Type", "application/json")
	hc := c.h3http
	if hc == nil {
		hc = &http.Client{Timeout: minimaxH3Timeout}
	}
	resp, err := hc.Do(req)
	if err != nil {
		return "", fmt.Errorf("minimax h3: %w", err) // rede/timeout: transitório (a cobrança pode ter ocorrido — sem retry aqui)
	}
	defer resp.Body.Close()
	b, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if resp.StatusCode != http.StatusOK {
		return "", classifyH3(resp.StatusCode, b)
	}
	var d struct {
		Data []struct {
			URL   string `json:"url"`
			Error *struct {
				Code    string `json:"code"`
				Message string `json:"message"`
			} `json:"error"`
		} `json:"data"`
	}
	if err := json.Unmarshal(b, &d); err != nil {
		return "", fmt.Errorf("minimax h3: resposta inválida: %w", err)
	}
	for _, it := range d.Data {
		if it.Error == nil && it.URL != "" {
			return it.URL, nil
		}
	}
	if len(d.Data) > 0 && d.Data[0].Error != nil {
		e := d.Data[0].Error
		return "", classifyH3Code(e.Code, fmt.Errorf("minimax h3 imagem falhou: %s (%s)", e.Message, e.Code))
	}
	return "", fmt.Errorf("minimax h3: sem imagem no resultado")
}

// Códigos internos da MiniMax (doc de erros + descrições dos endpoints).
//
//	quota:     1008 saldo insuficiente · 2053 crédito insuficiente · 2067 limite de uso e consumo de
//	           crédito desligado · 2068 plano não suporta o modelo · 2056 limite do M Plan
//	moderação: 1026 prompt melhorado reprovado · 1027 imagem gerada reprovada
var (
	h3QuotaCodes   = map[string]bool{"1008": true, "2053": true, "2067": true, "2068": true, "2056": true}
	h3ModerateCode = map[string]bool{"1026": true, "1027": true}
	h3CodeRe       = regexp.MustCompile(`\((\d{3,5})\)\s*$`)
)

// classifyH3Code — classe do erro por código interno (por imagem ou extraído da message).
func classifyH3Code(code string, err error) error {
	switch {
	case h3QuotaCodes[code]:
		return gerr.WrapQuota(err)
	case h3ModerateCode[code]:
		return gerr.WrapConfig("conteúdo recusado pela moderação do provedor de mídia", err)
	}
	return err // transitório: retentar (com nova cobrança possível) é decisão de quem chamou
}

// classifyH3 — erro HTTP ≠ 200 → gerr classificado pela ação que cabe a quem chamou.
//
//	402 / código de saldo → Quota   (decisão humana: recarregar ou trocar de modelo)
//	400 / 401 / 422       → Config  (retentar nunca adianta: parâmetro, credencial, moderação)
//	429 / 5xx / outros    → Transient (limite por minuto, instabilidade)
func classifyH3(status int, body []byte) error {
	var e struct {
		Error struct {
			Type    string `json:"type"`
			Message string `json:"message"`
		} `json:"error"`
	}
	_ = json.Unmarshal(body, &e)
	msg := e.Error.Message
	if msg == "" {
		msg = clipStr(string(body), 300)
	}
	code := ""
	if m := h3CodeRe.FindStringSubmatch(msg); m != nil {
		code = m[1]
	}
	err := fmt.Errorf("minimax h3 http %d: %s", status, clipStr(msg, 300))
	if h3QuotaCodes[code] || status == http.StatusPaymentRequired || gerr.IsQuotaBody(status, msg) {
		return gerr.WrapQuota(err)
	}
	switch status {
	case http.StatusBadRequest:
		return gerr.WrapConfig("pedido de imagem recusado pelo provedor de mídia (parâmetros inválidos)", err)
	case http.StatusUnauthorized:
		return gerr.WrapConfig("credencial do provedor de mídia inválida", err)
	case http.StatusUnprocessableEntity:
		return gerr.WrapConfig("conteúdo recusado pela moderação do provedor de mídia", err)
	}
	return err
}
