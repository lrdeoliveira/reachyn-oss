// Package video — geração de vídeo. Clipes via sidecar de CLIs no host (ver clibridge.go),
// Magnific (API schema-driven, ver magnific.go), MiniMax Hailuo direto (conta pré-paga, ver
// minimax.go) e ComfyUI local (prévia de movimento, ver comfy.go); Veo premium via operação
// longa do Google Gemini (ver google.go, desligado pelo Google em 22/10/2026) e o substituto,
// Gemini Omni, pela Interactions API (ver omni.go).
// Timeouts longos e explícitos (jobs de vídeo levam minutos) — lição River JobTimeout.
package video

import (
	"context"
	"fmt"
	"net/http"

	"github.com/redfoxcode/reachyn/engine/internal/provider/bridgealvo"
	"github.com/redfoxcode/reachyn/engine/internal/provider/higgsfield"
	"time"
)

type Client struct {
	googleKey    string              // chave do Google: vídeo premium (Omni, ver omni.go; Veo legado em google.go)
	googleBase   string              // base da API do Google; vazio = oficial (WithGoogleBase, testes)
	omniHTTP     *http.Client        // client do Omni (geração síncrona de minutos); nil = timeout próprio
	magnificKey  string              // chave do Magnific (API HTTP: clipe + fala sincronizada — ver magnific.go)
	magnificHTTP *http.Client        // client do Magnific: timeout maior que o do pacote (ver WithMagnific)
	heygenKey          string              // chave do HeyGen (API HTTP v3: heygen-video-1 e avatar/lip-sync — ver heygen.go)
	heygenBase         string              // base da API do HeyGen; vazio = oficial (WithHeygenBase, testes)
	heygenPollInterval time.Duration       // intervalo entre polls do HeyGen; 0 = 4s (testes podem reduzir)
	heygenHTTP         *http.Client        // client do HeyGen: timeout maior que o do pacote (ver WithHeygen)
	higgsfield   *higgsfield.Client  // Higgsfield (API REST: t2v/i2v) — ver higgsfield.go
	kieKey       string              // chave do KIE.ai (agregador multi-modal de vídeo) — ver kie.go
	mmx          *MinimaxVideoClient // MiniMax Hailuo DIRETO (conta pré-paga) — habilitado via WithMinimax
	comfyURL     string              // ComfyUI do operador: prévia de movimento LOCAL (ver comfy.go)
	bridgeURL    string              // reachyn-cli-bridge — vídeo via sidecar de CLIs (ver clibridge.go)
	bridgeToken  string
	bridgeMac    bridgealvo.Alvo // 2º sidecar (máquina local): CLIs que só existem lá — ver o pacote
	http         *http.Client
}

func New(googleKey string) *Client {
	return &Client{googleKey: googleKey, http: &http.Client{Timeout: 30 * time.Second}}
}

// WithKie configura a chave da API do KIE.ai para geração de vídeo e lip sync. Fluent.
func (c *Client) WithKie(kieKey string) *Client {
	c.kieKey = kieKey
	return c
}

// WithMinimax habilita o clipe via MiniMax Hailuo DIRETO (api.minimax.io) como provider "minimax"
// no roteamento — usa a conta MiniMax PRÉ-PAGA em vez de pagar o agregador por geração. Fluent.
func (c *Client) WithMinimax(key, baseURL string) *Client {
	c.mmx = NewMinimaxVideo(key, baseURL)

	return c
}

// H3Direct — clipe MiniMax-H3 (vídeo H3 pela API v2, conta paga), provider "minimax" com
// model "MiniMax-H3*". t2v se imageURL=="" (exige proporção concreta); i2v (first_frame) se preenchido
// (a proporção segue a imagem). duration em segundos (4 a 15). Ver minimax_h3.go.
// lastURL != "" (com imageURL) = o clipe termina nesse quadro (role last_frame). Os demais provedores
// (Hailuo direto, cli-bridge, ComfyUI, Google, HeyGen, Higgsfield) NÃO usam quadro final: ignoram.
func (c *Client) H3Direct(ctx context.Context, model, prompt, duration, aspect, imageURL, lastURL string) (string, error) {
	if c.mmx == nil {
		return "", fmt.Errorf("vídeo: MiniMax direto indisponível")
	}

	return c.mmx.H3Video(ctx, model, prompt, duration, aspect, "768P", imageURL, lastURL)
}

// HailuoDirect — clipe via MiniMax Hailuo DIRETO (conta pré-paga), provider "minimax". t2v se
// imageURL=="" ; i2v (first_frame) se preenchido. Hailuo ignora aspect (o i2v segue a imagem);
// duration "6"|"10". Sem MiniMax configurado → erro (o caller decide como seguir).
func (c *Client) HailuoDirect(ctx context.Context, model, prompt, duration, imageURL string) (string, error) {
	if c.mmx == nil {
		return "", fmt.Errorf("vídeo: MiniMax direto indisponível")
	}

	return c.mmx.HailuoVideo(ctx, model, prompt, duration, "768P", imageURL, "")
}
