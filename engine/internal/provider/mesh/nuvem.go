// nuvem.go — malha 3D por API paga (Tripo e Meshy), ao lado do motor local (ComfyUI/MLX).
//
// POR QUE EXISTE: o motor local só roda com o máquina local ou o GPU pequena ligados e leva de 4 a 20 min. A
// nuvem gera malha COM textura PBR em 1–3 min, a qualquer hora, direto da VPS. O pedido escolhe
// o motor pelo `model`: "tripo" ou "meshy" vêm pra cá; o resto segue no Alvo() de sempre.
//
// Contrato igual ao do Malha(): devolve os BYTES do GLB. O link do provedor expira (Tripo em 7
// dias, Meshy com URL assinada), então quem chama persiste no nosso bucket — nunca guarda o link.
//
// Docs lidas em 2026-12-08: developers.tripo3d.ai/en/docs/generation-image-to-model/standard e
// /task-query (API v3); docs.meshy.ai/api/image-to-3d (a API do Meshy exige plano Pro).
package mesh

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"strings"
	"time"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

const (
	// Modelos fixados: versão nova do provedor muda a malha, então a troca é decisão nossa.
	tripoModelo = "v3.1-20260211"
	meshyModelo = "latest"
	// Teto do GLB baixado: Tripo v3.1 sem face_limit passa de 100 MB em objetos complexos.
	nuvemMaxGLB = 300 << 20
)

// URLs base separadas para o teste apontar para um httptest.Server.
var (
	tripoBase      = "https://openapi.tripo3d.ai/v3"
	meshyBase      = "https://api.meshy.ai/openapi/v1"
	nuvemIntervalo = 5 * time.Second
	nuvemHTTP      = &http.Client{Timeout: 2 * time.Minute}
)

// WithNuvem liga os provedores pagos. Chave vazia = provedor desligado (o pedido vira erro claro).
func (c *Client) WithNuvem(tripoKey, meshyKey string) *Client {
	c.tripoKey = strings.TrimSpace(tripoKey)
	c.meshyKey = strings.TrimSpace(meshyKey)
	return c
}

// EhNuvem diz se o modelo pedido é de um provedor pago ("tripo" ou "meshy").
func EhNuvem(model string) bool {
	m := strings.ToLower(strings.TrimSpace(model))
	return m == "tripo" || m == "meshy"
}

func (c *Client) chaveNuvem(provedor string) (string, error) {
	switch strings.ToLower(provedor) {
	case "tripo":
		if c.tripoKey == "" {
			return "", gerr.Configf("malha 3D: Tripo não configurado (TRIPO_API_KEY)")
		}
		return c.tripoKey, nil
	case "meshy":
		if c.meshyKey == "" {
			return "", gerr.Configf("malha 3D: Meshy não configurado (MESHY_API_KEY)")
		}
		return c.meshyKey, nil
	}
	return "", gerr.Configf("malha 3D: provedor desconhecido %q", provedor)
}

// NuvemNos responde o /v1/mesh/health para os provedores pagos: só a CONFIGURAÇÃO (a chave
// existe). Bater na API a cada abertura da tela gastaria cota de requisição à toa.
func (c *Client) NuvemNos(provedor string) ([]string, error) {
	if _, err := c.chaveNuvem(provedor); err != nil {
		return nil, err
	}
	return []string{"nuvem:" + strings.ToLower(provedor)}, nil
}

// MalhaNuvem — imagem (URL pública do nosso bucket) → GLB texturizado, pelo provedor pedido.
func (c *Client) MalhaNuvem(ctx context.Context, provedor, imageURL string) ([]byte, string, error) {
	chave, err := c.chaveNuvem(provedor)
	if err != nil {
		return nil, "", err
	}
	if strings.TrimSpace(imageURL) == "" {
		return nil, "", gerr.Configf("malha 3D: escolha a imagem que vai virar objeto")
	}
	var glbURL string
	switch strings.ToLower(provedor) {
	case "tripo":
		glbURL, err = tripoGerar(ctx, chave, imageURL)
	default:
		glbURL, err = meshyGerar(ctx, chave, imageURL)
	}
	if err != nil {
		return nil, "", err
	}
	data, err := baixarGLB(ctx, glbURL)
	if err != nil {
		return nil, "", fmt.Errorf("malha 3D (%s): baixar o GLB: %w", provedor, err)
	}
	return data, "glb", nil
}

// ---------------------------------------------------------------- Tripo (API v3)

func tripoGerar(ctx context.Context, chave, imageURL string) (string, error) {
	var criado struct {
		Code    int    `json:"code"`
		Message string `json:"message"`
		Data    struct {
			TaskID string `json:"task_id"`
		} `json:"data"`
	}
	corpo := map[string]any{"input": imageURL, "model": tripoModelo, "texture": true, "pbr": true}
	if err := nuvemJSON(ctx, http.MethodPost, tripoBase+"/generation/image-to-model", chave, corpo, &criado, "Tripo"); err != nil {
		return "", err
	}
	if criado.Code != 0 || criado.Data.TaskID == "" {
		e := fmt.Errorf("malha 3D (Tripo): pedido recusado (code %d: %s)", criado.Code, criado.Message)
		if gerr.IsQuotaBody(0, criado.Message) {
			return "", gerr.WrapQuota(e)
		}
		return "", e
	}
	log.Printf("malha: Tripo tarefa %s criada", criado.Data.TaskID)
	for {
		var t struct {
			Code int `json:"code"`
			Data struct {
				Status       string  `json:"status"`
				Progress     int     `json:"progress"`
				ErrorMessage string  `json:"error_message"`
				Credits      float64 `json:"credits_consumed"`
				Output       struct {
					ModelURL    string `json:"model_url"`
					PbrModelURL string `json:"pbr_model_url"`
				} `json:"output"`
			} `json:"data"`
		}
		if err := nuvemJSON(ctx, http.MethodGet, tripoBase+"/tasks/"+criado.Data.TaskID, chave, nil, &t, "Tripo"); err != nil {
			return "", err
		}
		switch t.Data.Status {
		case "success":
			u := t.Data.Output.ModelURL
			if u == "" {
				u = t.Data.Output.PbrModelURL
			}
			if u == "" {
				return "", fmt.Errorf("malha 3D (Tripo): tarefa concluída sem model_url")
			}
			log.Printf("malha: Tripo tarefa %s pronta (%.2f créditos)", criado.Data.TaskID, t.Data.Credits)
			return u, nil
		case "failed", "cancelled", "banned", "expired":
			return "", fmt.Errorf("malha 3D (Tripo): tarefa %s: %s", t.Data.Status, t.Data.ErrorMessage)
		}
		if err := esperar(ctx); err != nil {
			return "", fmt.Errorf("malha 3D (Tripo): tempo esgotado esperando a tarefa %s: %w", criado.Data.TaskID, err)
		}
	}
}

// ---------------------------------------------------------------- Meshy (openapi v1)

func meshyGerar(ctx context.Context, chave, imageURL string) (string, error) {
	var criado struct {
		Result string `json:"result"`
	}
	corpo := map[string]any{
		"image_url": imageURL, "ai_model": meshyModelo, "should_texture": true,
		"enable_pbr": true, "target_formats": []string{"glb"},
	}
	if err := nuvemJSON(ctx, http.MethodPost, meshyBase+"/image-to-3d", chave, corpo, &criado, "Meshy"); err != nil {
		return "", err
	}
	if criado.Result == "" {
		return "", fmt.Errorf("malha 3D (Meshy): resposta sem id de tarefa")
	}
	log.Printf("malha: Meshy tarefa %s criada", criado.Result)
	for {
		var t struct {
			Status    string            `json:"status"`
			ModelURLs map[string]string `json:"model_urls"`
			Credits   float64           `json:"consumed_credits"`
			TaskError *struct {
				Message string `json:"message"`
			} `json:"task_error"`
		}
		if err := nuvemJSON(ctx, http.MethodGet, meshyBase+"/image-to-3d/"+criado.Result, chave, nil, &t, "Meshy"); err != nil {
			return "", err
		}
		switch t.Status {
		case "SUCCEEDED":
			if t.ModelURLs["glb"] == "" {
				return "", fmt.Errorf("malha 3D (Meshy): tarefa concluída sem GLB")
			}
			log.Printf("malha: Meshy tarefa %s pronta (%.0f créditos)", criado.Result, t.Credits)
			return t.ModelURLs["glb"], nil
		case "FAILED", "CANCELED":
			msg := ""
			if t.TaskError != nil {
				msg = t.TaskError.Message
			}
			return "", fmt.Errorf("malha 3D (Meshy): tarefa %s: %s", t.Status, msg)
		}
		if err := esperar(ctx); err != nil {
			return "", fmt.Errorf("malha 3D (Meshy): tempo esgotado esperando a tarefa %s: %w", criado.Result, err)
		}
	}
}

// ---------------------------------------------------------------- HTTP comum

// nuvemJSON — requisição autenticada com Bearer (chave só no header, nunca na URL). 402/saldo
// viram erro de COTA e 401/403 de CONFIGURAÇÃO: retentar não resolve chave errada nem conta sem
// crédito. O texto do provedor vai só para o log (white-label).
func nuvemJSON(ctx context.Context, metodo, url, chave string, corpo, saida any, nome string) error {
	var leitor io.Reader
	if corpo != nil {
		b, err := json.Marshal(corpo)
		if err != nil {
			return err
		}
		leitor = bytes.NewReader(b)
	}
	req, err := http.NewRequestWithContext(ctx, metodo, url, leitor)
	if err != nil {
		return err
	}
	req.Header.Set("Authorization", "Bearer "+chave)
	if corpo != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	resp, err := nuvemHTTP.Do(req)
	if err != nil {
		return fmt.Errorf("malha 3D (%s): %w", nome, err)
	}
	defer resp.Body.Close()
	b, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	// Saldo/cota ANTES do ramo de chave: a Tripo responde 403 (code 2010, "Insufficient balance")
	// para conta sem crédito, e tratar isso como "chave recusada" mandava o suporte caçar a chave
	// errada. O detalhe (com nome do provedor, JSON e request_id) fica no log via Unwrap/Detail;
	// o cliente só recebe a classe (Quota → 402 genérico na borda).
	switch {
	case resp.StatusCode == http.StatusPaymentRequired || gerr.IsQuotaBody(resp.StatusCode, string(b)):
		return gerr.WrapQuota(fmt.Errorf("malha 3D (%s): sem crédito ou plano sem API (HTTP %d): %s", nome, resp.StatusCode, resumo(b)))
	case resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusForbidden:
		return gerr.WrapConfig("o serviço de 3D na nuvem recusou o acesso — avise o suporte",
			fmt.Errorf("malha 3D (%s): chave recusada (HTTP %d): %s", nome, resp.StatusCode, resumo(b)))
	case resp.StatusCode >= 400:
		return fmt.Errorf("malha 3D (%s): HTTP %d: %s", nome, resp.StatusCode, resumo(b))
	}
	if err := json.Unmarshal(b, saida); err != nil {
		return fmt.Errorf("malha 3D (%s): resposta inválida: %w", nome, err)
	}
	return nil
}

func baixarGLB(ctx context.Context, url string) ([]byte, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return nil, err
	}
	resp, err := nuvemHTTP.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("HTTP %d", resp.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(resp.Body, nuvemMaxGLB+1))
	if err != nil {
		return nil, err
	}
	if len(data) > nuvemMaxGLB {
		return nil, fmt.Errorf("GLB acima de %d MB", nuvemMaxGLB>>20)
	}
	if len(data) < 4 || string(data[:4]) != "glTF" {
		return nil, fmt.Errorf("o arquivo baixado não é GLB")
	}
	return data, nil
}

func esperar(ctx context.Context) error {
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-time.After(nuvemIntervalo):
		return nil
	}
}

func resumo(b []byte) string {
	s := strings.TrimSpace(string(b))
	if len(s) > 300 {
		s = s[:300] + "…"
	}
	return s
}
