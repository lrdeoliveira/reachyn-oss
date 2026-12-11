// lyria.go — MÚSICA pelo Lyria, do Google (2026-12-11). Decisão do produto: "estamos usando Lyria
// Pro para músicas" / "não usa o KIE". Usa a mesma chave do Google da imagem.
//
// Contrato (ai.google.dev/gemini-api/docs/music-generation, conferido em 2026-12-11; chamada real
// com a chave de produção devolveu MP3 estéreo 44,1 kHz em 24 a 31 s):
//
//	POST {base}/models/{modelo}:generateContent   (header x-goog-api-key)
//	     {contents:[{parts:[{text}]}], generationConfig:{responseModalities:["AUDIO","TEXT"]}}
//	→ {candidates:[{content:{parts:[{text:"[[A0]]…"}, {inlineData:{mimeType:"audio/mpeg", data:<base64>}}]}}]}
//
// A ordem das partes não é garantida: percorre todas e pega a que tem áudio. A duração vai no texto
// do pedido e o modelo a trata como sugestão (pedimos 30 s e vieram 61 s): o corte exato é feito
// depois, no console (GenerateVideoJob::cortarAudio). White-label: os erros não citam o provedor.
package music

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strings"
	"time"
)

const lyriaBase = "https://generativelanguage.googleapis.com/v1beta"

// LyriaPadrao — o "Lyria Pro" escolhido.
const LyriaPadrao = "lyria-3-pro-preview"

// lyriaModelos — os ids aceitos (catálogo gen_models, provider "google").
var lyriaModelos = map[string]bool{
	"lyria-3-pro-preview":  true, // música inteira (padrão)
	"lyria-3.5":            true, // geração atual, música inteira
	"lyria-3-clip-preview": true, // trechos de até 30 s
}

// WithGoogle — liga a música pelo Lyria. Chave vazia = desligado.
func (c *Client) WithGoogle(key string) *Client {
	c.googleKey = strings.TrimSpace(key)
	if c.googleBase == "" {
		c.googleBase = lyriaBase
	}
	return c
}

// TemLyria diz se a música pelo Lyria está ligada.
func (c *Client) TemLyria() bool { return c.googleKey != "" }

// EhLyria diz se o modelo pedido é um Lyria (vazio também conta: o Lyria é o padrão).
func EhLyria(model string) bool {
	m := strings.TrimSpace(model)
	return m == "" || lyriaModelos[m] || strings.HasPrefix(m, "lyria")
}

// LyriaPedido monta o texto enviado ao modelo: descrição + duração sugerida + voz ou instrumental.
func LyriaPedido(prompt, lyrics string, instrumental bool, segundos int) string {
	var b strings.Builder
	b.WriteString(strings.TrimSpace(prompt))
	if segundos > 0 {
		fmt.Fprintf(&b, " The track is about %d seconds long, with a clear ending.", segundos)
	}
	if instrumental {
		b.WriteString(" Instrumental only, no vocals.")
	} else if l := strings.TrimSpace(lyrics); l != "" {
		b.WriteString("\n\nLyrics:\n")
		b.WriteString(l)
	}
	return b.String()
}

// LyriaMusic gera a faixa e devolve os bytes do MP3.
func (c *Client) LyriaMusic(ctx context.Context, model, prompt, lyrics string, instrumental bool, segundos int) ([]byte, error) {
	if c.googleKey == "" {
		return nil, fmt.Errorf("music: sem chave")
	}
	if strings.TrimSpace(prompt) == "" {
		return nil, fmt.Errorf("music: descrição vazia")
	}
	m := strings.TrimSpace(model)
	if !lyriaModelos[m] {
		m = LyriaPadrao
	}
	body, _ := json.Marshal(map[string]any{
		"contents":         []any{map[string]any{"parts": []any{map[string]string{"text": LyriaPedido(prompt, lyrics, instrumental, segundos)}}}},
		"generationConfig": map[string]any{"responseModalities": []string{"AUDIO", "TEXT"}},
	})
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.googleBase+"/models/"+m+":generateContent", bytes.NewReader(body))
	if err != nil {
		return nil, err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("x-goog-api-key", c.googleKey)
	// Música inteira leva ~30 s; o teto cobre fila e música longa.
	cli := &http.Client{Timeout: 280 * time.Second}
	res, err := cli.Do(req)
	if err != nil {
		return nil, fmt.Errorf("music: serviço indisponível: %w", err)
	}
	defer res.Body.Close()
	raw, _ := io.ReadAll(io.LimitReader(res.Body, 64<<20))
	if res.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("music: geração recusada (HTTP %d)", res.StatusCode)
	}
	var out struct {
		Candidates []struct {
			Content struct {
				Parts []struct {
					InlineData *struct {
						Data string `json:"data"`
					} `json:"inlineData"`
					InlineDataSnake *struct {
						Data string `json:"data"`
					} `json:"inline_data"`
				} `json:"parts"`
			} `json:"content"`
		} `json:"candidates"`
	}
	if err := json.Unmarshal(raw, &out); err != nil {
		return nil, fmt.Errorf("music: resposta ilegível")
	}
	for _, cand := range out.Candidates {
		for _, p := range cand.Content.Parts {
			d := p.InlineData
			if d == nil {
				d = p.InlineDataSnake
			}
			if d == nil || d.Data == "" {
				continue
			}
			audio, err := base64.StdEncoding.DecodeString(d.Data)
			if err != nil || len(audio) == 0 {
				return nil, fmt.Errorf("music: áudio ilegível")
			}
			return audio, nil
		}
	}
	return nil, fmt.Errorf("music: a geração não devolveu áudio")
}
