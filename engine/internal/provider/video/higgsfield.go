// higgsfield.go — clipe (t2v / i2v) via API REST do Higgsfield. O contrato HTTP, o polling e a
// tabela curada de modelos vivem em provider/higgsfield; aqui só a ponte para o cliente de vídeo.
//
// White-label (#6): erros não citam o provedor.
package video

import (
	"context"
	"fmt"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
	"github.com/redfoxcode/reachyn/engine/internal/provider/higgsfield"
)

// WithHiggsfield — habilita o Higgsfield como provedor de vídeo. Credencial "KEY_ID:KEY_SECRET";
// vazia/incompleta = desligado. Fluent.
func (c *Client) WithHiggsfield(credential string) *Client {
	c.higgsfield = higgsfield.New(credential)
	return c
}

// HasHiggsfield — a credencial do Higgsfield está configurada?
func (c *Client) HasHiggsfield() bool { return c.higgsfield.Configured() }

// PingHiggsfield valida a credencial sem gastar saldo.
func (c *Client) PingHiggsfield(ctx context.Context) error { return c.higgsfield.Ping(ctx) }

// HiggsfieldVideo — gera 1 clipe. `model` = família do catálogo (ex.: "bytedance/seedance-2.5");
// refs vazio = t2v, senão i2v com a 1ª imagem (as extras não têm onde entrar). Devolve a URL
// efêmera (7 dias); quem chama persiste.
func (c *Client) HiggsfieldVideo(ctx context.Context, model, prompt, aspect, duration string, refs []string) (string, error) {
	if !c.HasHiggsfield() {
		return "", fmt.Errorf("vídeo: motor não configurado")
	}
	fam, ok := higgsfield.Lookup(model)
	if !ok || fam.Kind != higgsfield.KindVideo {
		return "", gerr.Configf("vídeo: modelo não suportado")
	}
	path, body, err := fam.Build(prompt, aspect, duration, refs)
	if err != nil {
		return "", err
	}

	return c.higgsfield.Run(ctx, path, body)
}

// HiggsfieldReferencia — reference-to-video: o vídeo de referência (ex.: a prévia em blocos) dita
// câmera, posição e tempo; as imagens dão a aparência ("image N" no prompt, na ordem). Devolve a
// URL efêmera (7 dias); quem chama persiste.
func (c *Client) HiggsfieldReferencia(ctx context.Context, model, prompt, aspect, duration, resolution string, images, videos []string) (string, error) {
	if !c.HasHiggsfield() {
		return "", fmt.Errorf("vídeo: motor não configurado")
	}
	fam, ok := higgsfield.Lookup(model)
	if !ok || fam.Kind != higgsfield.KindVideo {
		return "", gerr.Configf("vídeo: modelo não suportado")
	}
	path, body, err := fam.BuildRef(prompt, aspect, duration, resolution, images, videos)
	if err != nil {
		return "", err
	}

	return c.higgsfield.Run(ctx, path, body)
}
