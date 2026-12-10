// higgsfield.go — imagem (t2i / i2i) via API REST do Higgsfield. Contrato HTTP, polling e tabela
// de modelos vivem em provider/higgsfield; aqui só a ponte para o cliente de imagem.
//
// White-label (#6): erros não citam o provedor.
package image

import (
	"context"
	"fmt"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
	"github.com/redfoxcode/reachyn/engine/internal/provider/higgsfield"
)

// WithHiggsfield — liga a API do Higgsfield no cliente de imagem. Credencial "KEY_ID:KEY_SECRET";
// vazia = desligado (erro claro em runtime, sem cair em outro motor). Fluent.
func (c *Client) WithHiggsfield(credential string) *Client {
	c.higgsfield = higgsfield.New(credential)
	return c
}

// HasHiggsfield — a credencial do Higgsfield está configurada?
func (c *Client) HasHiggsfield() bool { return c.higgsfield.Configured() }

// HiggsfieldImage — gera imagem. `model` = família do catálogo (ex.: "alibaba/qwen-image-3");
// imageURLs não-vazio = workflow de edição/i2i (erro de contrato se o modelo não tem). O estilo
// entra no prompt (StyledPrompt), como nos outros motores. Devolve a URL efêmera.
func (c *Client) HiggsfieldImage(ctx context.Context, model, prompt, aspect, style string, imageURLs []string) (string, error) {
	if !c.HasHiggsfield() {
		return "", fmt.Errorf("imagem: motor não configurado")
	}
	fam, ok := higgsfield.Lookup(model)
	if !ok || fam.Kind != higgsfield.KindImage {
		return "", gerr.Configf("imagem: modelo não suportado")
	}
	path, body, err := fam.Build(StyledPrompt(prompt, style), aspect, "", imageURLs)
	if err != nil {
		return "", err
	}

	return c.higgsfield.Run(ctx, path, body)
}
