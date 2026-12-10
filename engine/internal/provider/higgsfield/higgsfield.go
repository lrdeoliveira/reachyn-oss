// Package higgsfield — cliente da API pública (REST assíncrona) do Higgsfield, para imagem e vídeo.
//
// Contrato (doc oficial lida em 2026-12-07, https://docs.higgsfield.ai/docs/llms.txt):
//
//	base       https://api.higgsfield.ai
//	auth       Authorization: Key <chave como foi copiada>   (só no servidor)
//	criar      POST /{modelo}/{workflow}  + Idempotency-Key  → {status:"queued", request_id, status_url, cancel_url}
//	consultar  GET  status_url (/requests/{id}/status)       → status: queued | in_progress | completed |
//	                                                            failed | nsfw | canceled
//	saída      completed → images[].url (imagem) ou video.url (vídeo); arquivos expiram em 7 dias
//	referência imagem de entrada = URL HTTPS pública (image_url / image_urls)
//	erros      {"detail": ...}; 401 credencial · 403 saldo · 404 · 422 validação · 429 fila cheia · 5xx
//
// Cada endpoint tem schema FECHADO (additionalProperties:false): mandar um campo que o modelo não
// declara devolve 422. Por isso o corpo é montado a partir de uma tabela curada (models.go) com o
// que a doc de cada família declara — não de um corpo genérico.
//
// Cobrança: a API é pré-paga (saldo em US$, ≥ US$ 5), separada da assinatura do app. Só gerações
// concluídas cobram; failed/nsfw/canceled estornam.
//
// White-label (#6): erros que sobem pro cliente não citam o provedor; o detalhe vai pro log.
package higgsfield

import (
	"bytes"
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"net/url"
	"strings"
	"time"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

const defaultBase = "https://api.higgsfield.ai"

// Client — cliente HTTP da API. Zero value não é usável: use New.
type Client struct {
	key      string // credencial COMPLETA, como foi copiada de open.higgsfield.ai/api-keys
	base     string
	http     *http.Client
	interval time.Duration // espera entre polls
	maxPolls int           // teto de consultas (interval × maxPolls < timeout dos jobs)
}

// New aceita a credencial como "KEY_ID:KEY_SECRET" (formato do cabeçalho; é como ela é guardada no
// console e em HIGGSFIELD_API_KEY). Credencial vazia ou sem o ":" = desligado (Configured()==false).
func New(credential string) *Client {
	c := &Client{
		base:     defaultBase,
		http:     &http.Client{Timeout: 60 * time.Second},
		interval: 4 * time.Second,
		maxPolls: 150, // ≈ 10 min
	}
	c.key = NormalizeCredential(credential)

	return c
}

// NormalizeCredential — a chave vai "como foi copiada" (guia oficial de integração da Higgsfield,
// 2026-12-07): nada de exigir ou montar "id:secret" aqui. Só tira espaços e um "Key " colado por
// engano na frente, porque o esquema "Key" é acrescentado no cabeçalho.
func NormalizeCredential(credential string) string {
	k := strings.TrimSpace(credential)
	if len(k) > 4 && strings.EqualFold(k[:4], "key ") {
		k = strings.TrimSpace(k[4:])
	}

	return k
}

// JoinCredential monta "id:secret" a partir de HIGGSFIELD_API_KEY + HIGGSFIELD_API_SECRET
// quando a chave vem em dois envs. Se key já traz o ":" (formato completo), vence.
func JoinCredential(key, secret string) string {
	key, secret = strings.TrimSpace(key), strings.TrimSpace(secret)
	if strings.Contains(key, ":") || secret == "" || key == "" {
		return key
	}

	return key + ":" + secret
}

// WithBase troca a URL base (testes). Fluent.
func (c *Client) WithBase(u string) *Client {
	c.base = strings.TrimRight(u, "/")
	return c
}

// WithPolling ajusta intervalo e teto de consultas (testes). Fluent.
func (c *Client) WithPolling(interval time.Duration, maxPolls int) *Client {
	c.interval, c.maxPolls = interval, maxPolls
	return c
}

// Configured — há credencial?
func (c *Client) Configured() bool { return c != nil && c.key != "" }

func (c *Client) auth(req *http.Request) {
	req.Header.Set("Authorization", "Key "+c.key)
	req.Header.Set("Accept", "application/json")
}

// Ping valida a credencial SEM gerar nada pago: GET de status de um request inexistente.
// Doc: credencial inválida = 401; request não encontrado = 404 (= autenticou).
func (c *Client) Ping(ctx context.Context) error {
	if !c.Configured() {
		return fmt.Errorf("higgsfield: sem chave")
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, c.base+"/requests/00000000-0000-0000-0000-000000000000/status", nil)
	if err != nil {
		return err
	}
	c.auth(req)
	resp, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusForbidden {
		return fmt.Errorf("higgsfield: chave inválida (http %d)", resp.StatusCode)
	}
	if resp.StatusCode >= 500 {
		return fmt.Errorf("higgsfield: indisponível (http %d)", resp.StatusCode)
	}

	return nil
}

// Output — o que a geração concluída devolve.
type Output struct {
	URL string
}

type statusResp struct {
	Status    string `json:"status"`
	RequestID string `json:"request_id"`
	StatusURL string `json:"status_url"`
	Error     any    `json:"error"`
	Images    []struct {
		URL string `json:"url"`
	} `json:"images"`
	Video struct {
		URL string `json:"url"`
	} `json:"video"`
}

func (r statusResp) firstURL() string {
	for _, im := range r.Images {
		if u := strings.TrimSpace(im.URL); u != "" {
			return u
		}
	}

	return strings.TrimSpace(r.Video.URL)
}

// Run cria o job em POST /{path} e espera o resultado. Devolve a URL efêmera (7 dias) — quem
// chama persiste no S3. Nunca reenvia o POST sozinho (cada tentativa bem-sucedida é cobrada);
// a Idempotency-Key existe para o caller poder retentar com segurança, ver RunWithKey.
func (c *Client) Run(ctx context.Context, path string, body map[string]any) (string, error) {
	return c.RunWithKey(ctx, path, body, newIdempotencyKey())
}

// RunWithKey — igual a Run, com a Idempotency-Key fornecida.
func (c *Client) RunWithKey(ctx context.Context, path string, body map[string]any, idemKey string) (string, error) {
	if !c.Configured() {
		return "", fmt.Errorf("geração: motor não configurado")
	}
	sub, err := c.submit(ctx, path, body, idemKey)
	if err != nil {
		return "", err
	}
	if u := sub.firstURL(); sub.Status == "completed" && u != "" {
		return u, nil
	}

	return c.poll(ctx, sub)
}

func (c *Client) submit(ctx context.Context, path string, body map[string]any, idemKey string) (statusResp, error) {
	raw, err := json.Marshal(body)
	if err != nil {
		return statusResp{}, err
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.base+"/"+strings.TrimLeft(path, "/"), bytes.NewReader(raw))
	if err != nil {
		return statusResp{}, err
	}
	c.auth(req)
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Idempotency-Key", idemKey)
	resp, err := c.http.Do(req)
	if err != nil {
		return statusResp{}, err
	}
	defer resp.Body.Close()
	if resp.StatusCode >= 400 {
		return statusResp{}, httpError("envio", resp)
	}
	var d statusResp
	if err := json.NewDecoder(resp.Body).Decode(&d); err != nil {
		return statusResp{}, err
	}
	if d.RequestID == "" {
		return statusResp{}, fmt.Errorf("geração: envio sem identificador de tarefa")
	}

	return d, nil
}

// statusURL — usa o status_url devolvido (a doc manda usar as URLs retornadas), mas só se o host
// for o da API: a chave NUNCA pode ser enviada a outro host por causa de um corpo adulterado.
func (c *Client) statusURL(s statusResp) string {
	fallback := c.base + "/requests/" + url.PathEscape(s.RequestID) + "/status"
	u, err := url.Parse(s.StatusURL)
	b, berr := url.Parse(c.base)
	if err != nil || berr != nil || s.StatusURL == "" || u.Host != b.Host || u.Scheme != b.Scheme {
		return fallback
	}

	return s.StatusURL
}

func (c *Client) poll(ctx context.Context, sub statusResp) (string, error) {
	target := c.statusURL(sub)
	for i := 0; i < c.maxPolls; i++ {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, target, nil)
		if err != nil {
			return "", err
		}
		c.auth(req)
		if resp, err := c.http.Do(req); err == nil {
			if resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusForbidden {
				e := httpError("consulta", resp)
				resp.Body.Close()

				return "", e
			}
			var d statusResp
			dErr := json.NewDecoder(resp.Body).Decode(&d)
			resp.Body.Close()
			// 5xx / corpo ilegível = transitório: tenta de novo no próximo ciclo.
			if dErr == nil && resp.StatusCode < 500 {
				switch strings.ToLower(d.Status) {
				case "completed":
					if u := d.firstURL(); u != "" {
						return u, nil
					}

					return "", fmt.Errorf("geração: concluída sem resultado")
				case "failed":
					log.Printf("higgsfield: request %s falhou: %v", sub.RequestID, d.Error)

					return "", fmt.Errorf("geração: o provedor de mídia não conseguiu gerar")
				case "nsfw":
					return "", gerr.Configf("geração: conteúdo recusado pela moderação do provedor de mídia")
				case "canceled", "cancelled":
					return "", fmt.Errorf("geração: cancelada")
				}
			}
		}
		select {
		case <-ctx.Done():
			c.cancel(sub.RequestID)

			return "", ctx.Err()
		case <-time.After(c.interval):
		}
	}
	c.cancel(sub.RequestID)

	return "", fmt.Errorf("geração: tempo esgotado após %d verificações", c.maxPolls)
}

// cancel — parar de consultar NÃO cancela a geração na Higgsfield (ela segue e cobra). Por isso,
// ao desistir (tempo esgotado ou pedido cancelado aqui), avisa a API. Melhor esforço: contexto
// próprio e curto (o do job pode já ter morrido), URL montada sobre a base (a chave nunca vai a
// outro host) e erro só no log — ela pode já ter terminado e não ser mais cancelável.
func (c *Client) cancel(requestID string) {
	if requestID == "" {
		return
	}
	ctx, done := context.WithTimeout(context.Background(), 10*time.Second)
	defer done()
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.base+"/requests/"+url.PathEscape(requestID)+"/cancel", nil)
	if err != nil {
		return
	}
	c.auth(req)
	resp, err := c.http.Do(req)
	if err != nil {
		log.Printf("higgsfield: cancelar %s: %v", requestID, err)

		return
	}
	resp.Body.Close()
	log.Printf("higgsfield: cancelar %s: http %d", requestID, resp.StatusCode)
}

// httpError classifica o erro HTTP pela ação que cabe a quem chamou (ver gerr). O corpo vai só
// pro log — pode citar o provedor; a mensagem pública não.
func httpError(op string, resp *http.Response) error {
	b, _ := io.ReadAll(io.LimitReader(resp.Body, 400))
	log.Printf("higgsfield: %s http %d: %s", op, resp.StatusCode, strings.TrimSpace(string(b)))
	switch resp.StatusCode {
	case http.StatusBadRequest, http.StatusUnprocessableEntity, http.StatusNotFound:
		return gerr.Configf("geração: o provedor de mídia recusou os parâmetros (http %d)", resp.StatusCode)
	case http.StatusUnauthorized:
		return gerr.Configf("geração: credencial do provedor de mídia inválida")
	case http.StatusForbidden:
		return gerr.Quotaf("geração: saldo do provedor de mídia insuficiente")
	default: // 409/423/429/5xx: transitório
		return fmt.Errorf("geração: %s http %d", op, resp.StatusCode)
	}
}

func newIdempotencyKey() string {
	var b [16]byte
	_, _ = rand.Read(b[:])
	h := hex.EncodeToString(b[:])

	return h[0:8] + "-" + h[8:12] + "-" + h[12:16] + "-" + h[16:20] + "-" + h[20:]
}
