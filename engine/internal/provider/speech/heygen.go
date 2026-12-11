package speech

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strings"
)

// 🎙️ HeyGen Voice 1 (texto para fala) — POST /v3/models/audio/tts, síncrono: a resposta já traz
// `audio_url` e `duration` (doc oficial: developers.heygen.com/docs/voices/heygen-voice-speech,
// conferida em 2026-12-11). Modelos: heygen-voice-1 (US$ 15 por 1 M de caracteres) e
// heygen-voice-1-turbo (US$ 4 por 1 M). voice_id = voz pública ACTIVE ou clone do workspace.
//
// White-label (#6): os erros devolvidos não citam o provedor.

const heygenSpeechBase = "https://api.heygen.com"

// heygenSpeechModels — slugs aceitos (provider_model_id do catálogo). Turbo-free fica de fora:
// capacidade compartilhada, sem garantia de resposta.
var heygenSpeechModels = map[string]bool{"heygen-voice-1": true, "heygen-voice-1-turbo": true}

// IsHeygenSpeech — o modelo pedido é a voz da HeyGen?
func IsHeygenSpeech(model string) bool {
	return heygenSpeechModels[strings.ToLower(strings.TrimSpace(model))]
}

func (c *Client) WithHeygen(key string) *Client {
	c.heygenKey = strings.TrimSpace(key)
	return c
}

// withHeygenBase — só para testes (servidor falso).
func (c *Client) withHeygenBase(base string) *Client {
	c.heygenBase = strings.TrimRight(base, "/")
	return c
}

func (c *Client) heygenURL() string {
	if c.heygenBase != "" {
		return c.heygenBase
	}
	return heygenSpeechBase
}

// heygenLang — a API quer o código curto ("pt", "en"); o Reachyn usa "pt-BR"/"en-US".
func heygenLang(lang string) string {
	l := strings.ToLower(strings.TrimSpace(lang))
	if i := strings.IndexAny(l, "-_"); i > 0 {
		l = l[:i]
	}
	return l
}

// HeygenTTS — sintetiza `text` com a voz `voiceID` e devolve os bytes do MP3.
func (c *Client) HeygenTTS(ctx context.Context, model, text, voiceID, lang string) ([]byte, string, error) {
	if c.heygenKey == "" {
		return nil, "", fmt.Errorf("narração: motor não configurado")
	}
	model = strings.ToLower(strings.TrimSpace(model))
	if !heygenSpeechModels[model] {
		return nil, "", fmt.Errorf("narração: modelo de voz desconhecido")
	}
	if strings.TrimSpace(voiceID) == "" {
		return nil, "", fmt.Errorf("narração: escolha uma voz deste modelo")
	}
	body := map[string]any{
		"model":    model,
		"voice_id": strings.TrimSpace(voiceID),
		"text":     text,
		"output_format": map[string]any{
			"encoding": "mp3", "sample_rate_hertz": 44100, "bitrate_bps": 192000,
		},
	}
	if l := heygenLang(lang); l != "" {
		body["language"] = l
	}
	raw, _ := json.Marshal(body)
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.heygenURL()+"/v3/models/audio/tts", bytes.NewReader(raw))
	if err != nil {
		return nil, "", err
	}
	req.Header.Set("X-Api-Key", c.heygenKey)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.http.Do(req)
	if err != nil {
		return nil, "", fmt.Errorf("narração: %w", err)
	}
	defer resp.Body.Close()
	resBody, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<20))
	if resp.StatusCode != http.StatusOK {
		return nil, "", fmt.Errorf("narração: o motor recusou (http %d): %s", resp.StatusCode, trechoErro(resBody))
	}
	// A resposta pode vir direto ou embrulhada em "data" (padrão das outras rotas v3).
	var out struct {
		AudioURL string `json:"audio_url"`
		Data     struct {
			AudioURL string `json:"audio_url"`
		} `json:"data"`
	}
	_ = json.Unmarshal(resBody, &out)
	url := out.AudioURL
	if url == "" {
		url = out.Data.AudioURL
	}
	if url == "" {
		return nil, "", fmt.Errorf("narração: resposta sem áudio")
	}
	areq, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return nil, "", err
	}
	aresp, err := c.http.Do(areq)
	if err != nil {
		return nil, "", fmt.Errorf("narração: baixar áudio: %w", err)
	}
	defer aresp.Body.Close()
	if aresp.StatusCode != http.StatusOK {
		return nil, "", fmt.Errorf("narração: baixar áudio: http %d", aresp.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(aresp.Body, 100<<20))
	if err != nil || len(data) == 0 {
		return nil, "", fmt.Errorf("narração: áudio vazio")
	}
	return data, "mp3", nil
}

// trechoErro — mensagem do provedor encurtada (sem nome de provedor; só o motivo).
func trechoErro(b []byte) string {
	s := strings.TrimSpace(string(b))
	if len(s) > 300 {
		s = s[:300]
	}
	return s
}
