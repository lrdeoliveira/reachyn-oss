// clibridge.go — MÚSICA via reachyn-cli-bridge (2026-12-05: "passa a música pro mmx também").
// Mesmo sidecar no host da VPS que já serve imagem, vídeo e voz pela CLI mmx: a música sai pela
// ASSINATURA, não pela API direta da MiniMax.
//
// Contrato do bridge (sidecar, POST /v1/generate-music):
//
//	req  {provider:"mmx-music", prompt, lyrics, instrumental, model}
//	resp {ok, b64, ext, mime, provider, elapsed_ms} | {error}
//
// Devolve BYTES (o áudio nasce no host, IP privado): quem chama persiste via media.PersistBytes.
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

// WithCliBridge — liga a música pelo mmx. URL vazia = sem bridge (dev): cai na API direta.
func (c *Client) WithCliBridge(baseURL, token string) *Client {
	c.bridgeURL = strings.TrimRight(strings.TrimSpace(baseURL), "/")
	c.bridgeToken = token
	return c
}

// PeloMmx diz se a música sai pela assinatura do mmx (bridge configurado).
func (c *Client) PeloMmx() bool { return c.bridgeURL != "" }

// modelosMmx — os que a CLI aceita. Outro valor (ex.: id antigo do catálogo) vira o default dela.
var modelosMmx = map[string]bool{"music-3.0": true, "music-2.6": true, "music-2.6-free": true, "music-2.5+": true, "music-2.5": true}

// CliMusic — gera UMA faixa pelo mmx. Sem retry: roda na cota da assinatura e retentar gastaria
// duas vezes por um erro que costuma ser de contrato (letra grande demais, prompt vazio).
func (c *Client) CliMusic(ctx context.Context, model, prompt, lyrics string, instrumental bool) ([]byte, string, error) {
	if c.bridgeURL == "" {
		return nil, "", fmt.Errorf("cli-bridge: não configurado (CLI_BRIDGE_URL)")
	}
	payload := map[string]any{"provider": "mmx-music", "prompt": prompt, "lyrics": lyrics, "instrumental": instrumental}
	if m := strings.TrimSpace(model); modelosMmx[m] {
		payload["model"] = m
	}
	body, _ := json.Marshal(payload)
	req, _ := http.NewRequestWithContext(ctx, http.MethodPost, c.bridgeURL+"/v1/generate-music", bytes.NewReader(body))
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("X-Bridge-Token", c.bridgeToken)
	// Acima do timeout do bridge (300s + folga): quem corta é o bridge, que devolve o motivo.
	httpc := &http.Client{Timeout: 360 * time.Second}
	resp, err := httpc.Do(req)
	if err != nil {
		return nil, "", fmt.Errorf("cli-bridge música: %w", err)
	}
	defer resp.Body.Close()
	var out struct {
		OK    bool   `json:"ok"`
		B64   string `json:"b64"`
		Ext   string `json:"ext"`
		Error string `json:"error"`
	}
	raw, _ := io.ReadAll(io.LimitReader(resp.Body, 64<<20))
	if err := json.Unmarshal(raw, &out); err != nil {
		return nil, "", fmt.Errorf("cli-bridge música: resposta inválida (HTTP %d)", resp.StatusCode)
	}
	if !out.OK {
		if out.Error == "" {
			out.Error = fmt.Sprintf("HTTP %d", resp.StatusCode)
		}
		return nil, "", fmt.Errorf("cli-bridge música: %s", out.Error)
	}
	data, err := base64.StdEncoding.DecodeString(out.B64)
	if err != nil || len(data) == 0 {
		return nil, "", fmt.Errorf("cli-bridge música: áudio vazio")
	}
	ext := out.Ext
	if ext == "" {
		ext = "mp3"
	}
	return data, ext, nil
}
