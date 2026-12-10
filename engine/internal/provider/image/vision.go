// vision.go — LEITURA de imagem (visão): descreve/analisa uma ou mais imagens e devolve TEXTO.
// Não gera nada; é o que alimenta o juiz da malha 3D, a ficha de personagem e o brief visual do
// carrossel.
//
// Roda na chave do Google AI Studio que o cliente de imagem já tem (generateContent). As imagens
// vão INLINE em base64, e não por link: o nosso S3 recusa o download de terceiros (403), então
// mandar a URL devolvia "não consegui ler a imagem" com status 200 — um erro que se disfarça de
// resposta.
//
// White-label (#6): erros não citam o provedor.
package image

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net/http"
	"regexp"
	"strings"
)

// defaultVisionModel — modelo que LÊ imagem, na chave do Google AI Studio que o engine já usa
// (a mesma da reserva de texto). Configurável por chamada: `model` vazio cai aqui.
//
// A leitura rodava na conta MiniMax até 2026-12-09. Saiu de lá porque a cota daquela conta é
// uma só para texto, imagem e leitura, e o Reachyn a esvaziava (decisão do dono: MiniMax
// fica só em outro produto). O histórico de quebras silenciosas daquela conta (nome de modelo que
// nunca existiu, modelo desativado) é o motivo de existir uma reserva e um log abaixo.
const defaultVisionModel = "gemini-3.8-flash"

// reservaVisionModel — segundo modelo, tentado quando o provedor RECUSA o primeiro (modelo
// desativado, cota do modelo, parâmetro). É um apelido que o provedor mantém apontado para o
// Flash vigente, então não envelhece junto com o nome do padrão.
const reservaVisionModel = "gemini-flash-latest"

// visionBaseURL — var (e não const) só para o teste apontar para um servidor falso.
var visionBaseURL = googleImageBase

// pensamentoRe — bloco de raciocínio que alguns modelos devolvem junto da resposta.
var pensamentoRe = regexp.MustCompile(`(?s)<think>.*?</think>`)

// VisionDescribe — lê UMA imagem (data URL base64) e responde ao `prompt`.
func (c *Client) VisionDescribe(ctx context.Context, model, prompt, imageDataURL string) (string, error) {
	if strings.TrimSpace(imageDataURL) == "" {
		return "", fmt.Errorf("leitura de imagem: sem imagem")
	}

	return c.VisionDescribeMany(ctx, model, prompt, []string{imageDataURL})
}

// VisionDescribeMany — lê VÁRIAS imagens de uma vez (brief visual do carrossel: até 6 refs).
func (c *Client) VisionDescribeMany(ctx context.Context, model, prompt string, imageDataURLs []string) (string, error) {
	if c.googleKey == "" {
		return "", fmt.Errorf("leitura de imagem: motor não configurado")
	}
	partes := []map[string]any{}
	for _, u := range imageDataURLs {
		s := strings.TrimSpace(u)
		if s == "" {
			continue
		}
		mime, dados, ok := partesDoDataURL(reduzirDataURL(s))
		if !ok {
			continue
		}
		partes = append(partes, map[string]any{"inlineData": map[string]string{"mimeType": mime, "data": dados}})
	}
	if len(partes) == 0 {
		return "", fmt.Errorf("leitura de imagem: sem imagem")
	}
	partes = append(partes, map[string]any{"text": prompt})

	primeiro := or(model, defaultVisionModel)
	out, err := c.visionCom(ctx, primeiro, partes)
	if err == nil || !errors.Is(err, errVisaoRecusada) || primeiro == reservaVisionModel {
		return out, err
	}
	log.Printf("visão: %q recusado, tentando a reserva %q", primeiro, reservaVisionModel)

	return c.visionCom(ctx, reservaVisionModel, partes)
}

// partesDoDataURL — separa "data:image/png;base64,AAAA" em tipo e conteúdo. Só aceita data URL
// de imagem em base64: link http não serve (o nosso S3 recusa o download de terceiros).
func partesDoDataURL(u string) (mime, dados string, ok bool) {
	const marca = ";base64,"
	i := strings.Index(u, marca)
	if !strings.HasPrefix(u, "data:image/") || i < 0 {
		return "", "", false
	}

	return u[len("data:"):i], u[i+len(marca):], true
}

// errVisaoRecusada — o provedor respondeu recusando o pedido (HTTP 4xx: modelo desativado,
// cota, parâmetro). Só este caso aciona a reserva: rede fora ou resposta vazia não melhoram
// trocando de modelo.
var errVisaoRecusada = errors.New("leitura de imagem: recusada")

// visionCom — um pedido de leitura com UM modelo.
func (c *Client) visionCom(ctx context.Context, model string, partes []map[string]any) (string, error) {
	body, _ := json.Marshal(map[string]any{
		"contents": []map[string]any{{"role": "user", "parts": partes}},
		"generationConfig": map[string]any{
			"maxOutputTokens": 2048,
			"thinkingConfig":  map[string]any{"thinkingBudget": 0},
		},
	})
	url := fmt.Sprintf("%s/models/%s:generateContent", visionBaseURL, model)
	req, _ := http.NewRequestWithContext(ctx, http.MethodPost, url, bytes.NewReader(body))
	req.Header.Set(googleAuthHeader, c.googleKey)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.http.Do(req)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()
	raw, _ := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	if resp.StatusCode >= 400 && resp.StatusCode < 500 {
		// Server-side only (white-label): a maioria dos chamadores ENGOLE o erro da visão e cai
		// no default. O log com a mensagem CRUA é o que torna a próxima quebra visível na
		// primeira hora; ele nunca chega ao browser.
		log.Printf("visão: recusa do provedor (modelo=%q, http=%d): %s", model, resp.StatusCode, clipBody(raw))

		return "", fmt.Errorf("%w (http %d)", errVisaoRecusada, resp.StatusCode)
	}
	if resp.StatusCode >= 500 {
		return "", fmt.Errorf("leitura de imagem: http %d", resp.StatusCode)
	}
	var d struct {
		Candidates []struct {
			Content struct {
				Parts []struct {
					Text string `json:"text"`
				} `json:"parts"`
			} `json:"content"`
		} `json:"candidates"`
	}
	if err := json.Unmarshal(raw, &d); err != nil {
		return "", err
	}
	if len(d.Candidates) == 0 {
		return "", fmt.Errorf("leitura de imagem: resposta vazia")
	}
	var sb strings.Builder
	for _, p := range d.Candidates[0].Content.Parts {
		sb.WriteString(p.Text)
	}
	out := strings.TrimSpace(pensamentoRe.ReplaceAllString(sb.String(), ""))
	if out == "" {
		return "", fmt.Errorf("leitura de imagem: resposta vazia")
	}

	return out, nil
}

// or — override não-vazio, senão o default.
func or(override, def string) string {
	if override != "" {
		return override
	}

	return def
}
