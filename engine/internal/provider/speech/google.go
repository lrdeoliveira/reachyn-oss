// Package speech — suporte a TTS do Google Gemini via Generative Language API (Google AI Studio).
// Permite síntese de voz (áudio) de altíssima qualidade com custo em centavos, ideal para
// canais dark, documentários e vídeos longos, com suporte a estilos de atuação e tags.
package speech

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strings"
)

const (
	googleSpeechDefaultModel = "gemini-2.5-flash"
	googleSpeechBase         = "https://generativelanguage.googleapis.com/v1beta"
	googleAuthHeader         = "x-goog-api-key"
)

// WithGoogle — pendura a chave do Google para TTS.
func (c *Client) WithGoogle(key string) *Client {
	c.googleKey = strings.TrimSpace(key)
	return c
}

// GoogleEnabled — indica se o provedor Google está configurado para TTS.
func (c *Client) GoogleEnabled() bool {
	return c.googleKey != ""
}

// PingGoogle — valida a chave do Google sem custo chamando GET no modelo.
func (c *Client) PingGoogle(ctx context.Context) error {
	if c.googleKey == "" {
		return fmt.Errorf("sem chave google")
	}
	req, _ := http.NewRequestWithContext(ctx, http.MethodGet, fmt.Sprintf("%s/models/%s", googleSpeechBase, googleSpeechDefaultModel), nil)
	req.Header.Set(googleAuthHeader, c.googleKey)
	resp, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 200))
		return fmt.Errorf("google speech http %d: %s", resp.StatusCode, string(b))
	}
	return nil
}

// GoogleTTS — sintetiza texto para áudio via Gemini API multimodal audio generation.
// Devolve os bytes decodificados do áudio e a extensão ("wav" ou "mp3").
func (c *Client) GoogleTTS(ctx context.Context, model, text, voiceID, lang, style string) ([]byte, string, error) {
	if c.googleKey == "" {
		return nil, "", fmt.Errorf("voz google: api key não configurada")
	}

	model = strings.TrimSpace(model)
	if model == "" {
		model = googleSpeechDefaultModel
	}

	// Normaliza voz: se for vazia ou voz do ElevenLabs, mapeia para uma voz do Gemini.
	voice := "Puck"
	vLow := strings.ToLower(voiceID)
	switch {
	case strings.Contains(vLow, "aoede") || strings.Contains(vLow, "female") || strings.Contains(vLow, "mulher") || strings.Contains(vLow, "kore"):
		voice = "Kore"
	case strings.Contains(vLow, "fenrir") || strings.Contains(vLow, "deep") || strings.Contains(vLow, "grave"):
		voice = "Fenrir"
	case strings.Contains(vLow, "charon"):
		voice = "Charon"
	case strings.Contains(vLow, "puck"):
		voice = "Puck"
	case strings.TrimSpace(voiceID) != "" && !strings.Contains(voiceID, "Ey5") && len(voiceID) < 20:
		voice = voiceID
	}

	// Direção de estilo / prompt
	stylePrompt := "Leia o texto a seguir com tom natural e claro."
	switch strings.ToLower(strings.TrimSpace(style)) {
	case "dramatico", "documentario":
		stylePrompt = "Leia o texto a seguir como um narrador profissional de documentário histórico, com tom solene, sóbrio, dramático e cinematográfico."
	case "calmo":
		stylePrompt = "Leia o texto a seguir com tom calmo, acolhedor e voz estável."
	case "energetico":
		stylePrompt = "Leia o texto a seguir com energia, entusiasmo e ritmo dinâmico."
	case "sussurro":
		stylePrompt = "Leia o texto a seguir em tom de sussurro íntimo e suave."
	case "locutor":
		stylePrompt = "Leia o texto a seguir com voz marcante e ritmo de locução publicitária."
	}

	idioma := "português do Brasil"
	if strings.HasPrefix(strings.ToLower(lang), "en") {
		idioma = "inglês"
	}

	prompt := fmt.Sprintf("%s Idioma: %s. Fale APENAS o texto a seguir, sem comentários adicionais:\n\n%s", stylePrompt, idioma, text)

	reqBody := map[string]any{
		"contents": []map[string]any{
			{
				"parts": []map[string]any{
					{"text": prompt},
				},
			},
		},
		"generationConfig": map[string]any{
			"responseModalities": []string{"AUDIO"},
			"speechConfig": map[string]any{
				"voiceConfig": map[string]any{
					"prebuiltVoiceConfig": map[string]any{
						"voiceName": voice,
					},
				},
			},
		},
	}

	raw, err := json.Marshal(reqBody)
	if err != nil {
		return nil, "", err
	}

	url := fmt.Sprintf("%s/models/%s:generateContent", googleSpeechBase, model)
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, url, bytes.NewReader(raw))
	if err != nil {
		return nil, "", err
	}
	req.Header.Set(googleAuthHeader, c.googleKey)
	req.Header.Set("Content-Type", "application/json")

	resp, err := c.http.Do(req)
	if err != nil {
		return nil, "", err
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 500))
		return nil, "", fmt.Errorf("google speech %d: %s", resp.StatusCode, string(b))
	}

	var geminiResp struct {
		Candidates []struct {
			Content struct {
				Parts []struct {
					InlineData *struct {
						MimeType string `json:"mimeType"`
						Data     string `json:"data"`
					} `json:"inlineData"`
				} `json:"parts"`
			} `json:"content"`
		} `json:"candidates"`
	}

	if err := json.NewDecoder(resp.Body).Decode(&geminiResp); err != nil {
		return nil, "", fmt.Errorf("decodificar resposta google speech: %w", err)
	}

	if len(geminiResp.Candidates) == 0 || len(geminiResp.Candidates[0].Content.Parts) == 0 {
		return nil, "", fmt.Errorf("google speech: resposta vazia sem candidatos")
	}

	for _, part := range geminiResp.Candidates[0].Content.Parts {
		if part.InlineData != nil && part.InlineData.Data != "" {
			audioBytes, err := base64.StdEncoding.DecodeString(part.InlineData.Data)
			if err != nil {
				return nil, "", fmt.Errorf("decodificar base64 áudio: %w", err)
			}
			ext := "wav"
			if strings.Contains(strings.ToLower(part.InlineData.MimeType), "mp3") {
				ext = "mp3"
			}
			return audioBytes, ext, nil
		}
	}

	return nil, "", fmt.Errorf("google speech: nenhum dado de áudio inline encontrado")
}
