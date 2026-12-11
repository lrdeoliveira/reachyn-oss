// heygen.go — geração de VÍDEO, AVATAR/LIP SYNC e DUBLAGEM via API HTTP v3 do HeyGen (api.heygen.com).
// Cobre:
//   - Cena t2v / i2v via HeyGen Video 1 (POST /v3/models/videos)
//   - Fala sincronizada / Lip Sync, talking photo e avatares v3 (POST /v3/videos)
//   - Catálogo de avatares e vozes (GET /v3/avatars/looks, GET /v3/voices)
//   - Dublagem / tradução de vídeo (POST /v3/video-translations, GET /v3/video-translations/languages)
//
// White-label (#6): erros não citam o provedor.
package video

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"math"
	"net/http"
	"strconv"
	"strings"
	"time"
)

const defaultHeygenBase = "https://api.heygen.com"

// HeygenAvatar representa um apresentador (look) disponível na API v3.
type HeygenAvatar struct {
	ID                  string   `json:"id"`
	Name                string   `json:"name"`
	Gender              string   `json:"gender"`
	LooksCount          int      `json:"looks_count"`
	DefaultVoiceID      string   `json:"default_voice_id"`
	PreviewImageURL     string   `json:"preview_image_url"`
	PreviewVideoURL     string   `json:"preview_video_url"`
	SupportedAPIEngines []string `json:"supported_api_engines,omitempty"`
}

// HeygenVoice representa uma voz disponível para apresentadores na API v3.
type HeygenVoice struct {
	VoiceID         string `json:"voice_id"`
	Name            string `json:"name"`
	Language        string `json:"language"`
	Gender          string `json:"gender"`
	PreviewAudioURL string `json:"preview_audio_url"`
}

// HeygenAvatarReq define os parâmetros de geração de vídeo de apresentador (POST /v3/videos).
type HeygenAvatarReq struct {
	Mode         string `json:"mode"`         // "avatar" | "image"
	AvatarID     string `json:"avatarId"`     // obrigatório no modo avatar
	ImageURL     string `json:"imageUrl"`     // obrigatório no modo image
	Script       string `json:"script"`       // texto falado (quando AudioURL estiver vazio)
	VoiceID      string `json:"voiceId"`      // voz opcional para o script
	AudioURL     string `json:"audioUrl"`     // áudio pronto (alternativa ao script)
	Engine       string `json:"engine"`       // heygen-avatar-6-turbo | heygen-avatar-6 | avatar_iv | avatar_v | avatar_iii
	Resolution   string `json:"resolution"`   // 1080p | 2k
	MotionPrompt string `json:"motionPrompt"` // direção de movimento opcional
	Aspect       string `json:"aspect"`       // 9:16 | 16:9
}

// HeygenTranslateReq define os parâmetros de dublagem de vídeo (POST /v3/video-translations).
type HeygenTranslateReq struct {
	VideoURL       string `json:"videoUrl"`
	OutputLanguage string `json:"outputLanguage"`
	Mode           string `json:"mode"` // default "speed"
	Title          string `json:"title"`
}

// HeygenTranslateResult contém as URLs resultantes de uma dublagem concluída.
type HeygenTranslateResult struct {
	VideoURL string `json:"videoUrl"`
	SrtURL   string `json:"srtUrl"`
	VttURL   string `json:"vttUrl"`
}

// WithHeygen — habilita o HeyGen como provedor de vídeo. Chave vazia = desligado.
func (c *Client) WithHeygen(key string) *Client {
	c.heygenKey = strings.TrimSpace(key)
	if c.heygenHTTP == nil {
		c.heygenHTTP = &http.Client{Timeout: 120 * time.Second}
	}
	return c
}

// WithHeygenBase — troca a URL base da API do HeyGen (para testes). Vazio = oficial.
func (c *Client) WithHeygenBase(base string) *Client {
	c.heygenBase = strings.TrimRight(strings.TrimSpace(base), "/")
	return c
}

func (c *Client) heygenBaseURL() string {
	if c.heygenBase != "" {
		return c.heygenBase
	}
	return defaultHeygenBase
}

func (c *Client) heygenInterval() time.Duration {
	if c.heygenPollInterval > 0 {
		return c.heygenPollInterval
	}
	return 4 * time.Second
}

func isHeygenV3Engine(model string) bool {
	switch strings.TrimSpace(model) {
	case "heygen-avatar-6-turbo", "heygen-avatar-6", "avatar_iv", "avatar_v", "avatar_iii":
		return true
	default:
		return false
	}
}

// HasHeygen — a chave do HeyGen está configurada?
func (c *Client) HasHeygen() bool {
	return c.heygenKey != ""
}

// PingHeygen valida a chave sem gastar créditos, consultando o perfil e carteira do usuário (GET /v3/users/me).
func (c *Client) PingHeygen(ctx context.Context) error {
	if c.heygenKey == "" {
		return fmt.Errorf("vídeo: sem chave configurada")
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, c.heygenBaseURL()+"/v3/users/me", nil)
	if err != nil {
		return err
	}
	req.Header.Set("X-Api-Key", c.heygenKey)
	req.Header.Set("Accept", "application/json")

	resp, err := c.heygenHTTP.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return fmt.Errorf("vídeo: autenticação inválida (http %d: %s)", resp.StatusCode, sanitizeProviderErr(string(b)))
	}
	return nil
}

// HeygenListAvatars lista os avatares (looks) disponíveis (GET /v3/avatars/looks?limit=<limit>).
func (c *Client) HeygenListAvatars(ctx context.Context, limit int) ([]HeygenAvatar, error) {
	if c.heygenKey == "" {
		return nil, fmt.Errorf("apresentador: motor não configurado")
	}
	if limit <= 0 {
		limit = 50
	}
	endpoint := c.heygenBaseURL() + "/v3/avatars/looks?limit=" + strconv.Itoa(limit)
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, endpoint, nil)
	if err != nil {
		return nil, fmt.Errorf("apresentador: falha ao preparar consulta: %w", err)
	}
	req.Header.Set("X-Api-Key", c.heygenKey)
	req.Header.Set("Accept", "application/json")

	resp, err := c.heygenHTTP.Do(req)
	if err != nil {
		return nil, fmt.Errorf("apresentador: erro ao listar avatares: %w", err)
	}
	defer resp.Body.Close()

	if resp.StatusCode >= 400 {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return nil, fmt.Errorf("apresentador: listar avatares http %d: %s", resp.StatusCode, sanitizeProviderErr(string(b)))
	}

	var raw struct {
		Data json.RawMessage `json:"data"`
	}
	if err := json.NewDecoder(resp.Body).Decode(&raw); err != nil {
		return nil, fmt.Errorf("apresentador: resposta inválida ao listar avatares")
	}

	avatars := []HeygenAvatar{}
	trimmed := bytes.TrimSpace(raw.Data)
	if len(trimmed) == 0 || bytes.Equal(trimmed, []byte("null")) {
		return avatars, nil
	}
	if trimmed[0] == '[' {
		if err := json.Unmarshal(trimmed, &avatars); err != nil {
			return nil, fmt.Errorf("apresentador: formato de avatares inválido")
		}
		return avatars, nil
	}
	var wrapped struct {
		Looks   []HeygenAvatar `json:"looks"`
		Avatars []HeygenAvatar `json:"avatars"`
		Items   []HeygenAvatar `json:"items"`
	}
	if err := json.Unmarshal(trimmed, &wrapped); err != nil {
		return nil, fmt.Errorf("apresentador: formato de avatares inválido")
	}
	if len(wrapped.Looks) > 0 {
		return wrapped.Looks, nil
	}
	if len(wrapped.Avatars) > 0 {
		return wrapped.Avatars, nil
	}
	if len(wrapped.Items) > 0 {
		return wrapped.Items, nil
	}
	return avatars, nil
}

// HeygenListVoices lista as vozes disponíveis (GET /v3/voices?limit=<limit>).
func (c *Client) HeygenListVoices(ctx context.Context, limit int) ([]HeygenVoice, error) {
	if c.heygenKey == "" {
		return nil, fmt.Errorf("apresentador: motor não configurado")
	}
	if limit <= 0 {
		limit = 50
	}
	endpoint := c.heygenBaseURL() + "/v3/voices?limit=" + strconv.Itoa(limit)
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, endpoint, nil)
	if err != nil {
		return nil, fmt.Errorf("apresentador: falha ao preparar consulta: %w", err)
	}
	req.Header.Set("X-Api-Key", c.heygenKey)
	req.Header.Set("Accept", "application/json")

	resp, err := c.heygenHTTP.Do(req)
	if err != nil {
		return nil, fmt.Errorf("apresentador: erro ao listar vozes: %w", err)
	}
	defer resp.Body.Close()

	if resp.StatusCode >= 400 {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return nil, fmt.Errorf("apresentador: listar vozes http %d: %s", resp.StatusCode, sanitizeProviderErr(string(b)))
	}

	var raw struct {
		Data json.RawMessage `json:"data"`
	}
	if err := json.NewDecoder(resp.Body).Decode(&raw); err != nil {
		return nil, fmt.Errorf("apresentador: resposta inválida ao listar vozes")
	}

	voices := []HeygenVoice{}
	trimmed := bytes.TrimSpace(raw.Data)
	if len(trimmed) == 0 || bytes.Equal(trimmed, []byte("null")) {
		return voices, nil
	}
	if trimmed[0] == '[' {
		if err := json.Unmarshal(trimmed, &voices); err != nil {
			return nil, fmt.Errorf("apresentador: formato de vozes inválido")
		}
		return voices, nil
	}
	var wrapped struct {
		Voices []HeygenVoice `json:"voices"`
		Items  []HeygenVoice `json:"items"`
	}
	if err := json.Unmarshal(trimmed, &wrapped); err != nil {
		return nil, fmt.Errorf("apresentador: formato de vozes inválido")
	}
	if len(wrapped.Voices) > 0 {
		return wrapped.Voices, nil
	}
	if len(wrapped.Items) > 0 {
		return wrapped.Items, nil
	}
	return voices, nil
}

// HeygenTranslationLanguages lista os idiomas de dublagem disponíveis no plano atual
// (GET /v3/video-translations/languages).
func (c *Client) HeygenTranslationLanguages(ctx context.Context) ([]string, error) {
	if c.heygenKey == "" {
		return nil, fmt.Errorf("dublagem: motor não configurado")
	}
	endpoint := c.heygenBaseURL() + "/v3/video-translations/languages"
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, endpoint, nil)
	if err != nil {
		return nil, fmt.Errorf("dublagem: falha ao preparar consulta: %w", err)
	}
	req.Header.Set("X-Api-Key", c.heygenKey)
	req.Header.Set("Accept", "application/json")

	resp, err := c.heygenHTTP.Do(req)
	if err != nil {
		return nil, fmt.Errorf("dublagem: erro ao listar idiomas: %w", err)
	}
	defer resp.Body.Close()

	if resp.StatusCode >= 400 {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return nil, fmt.Errorf("dublagem: listar idiomas http %d: %s", resp.StatusCode, sanitizeProviderErr(string(b)))
	}

	var out struct {
		Data struct {
			AvailableOnCurrentPlan []string `json:"available_on_current_plan"`
		} `json:"data"`
	}
	if err := json.NewDecoder(resp.Body).Decode(&out); err != nil {
		return nil, fmt.Errorf("dublagem: resposta inválida ao listar idiomas")
	}
	if out.Data.AvailableOnCurrentPlan == nil {
		return []string{}, nil
	}
	return out.Data.AvailableOnCurrentPlan, nil
}

// HeygenGenerateAvatar gera um vídeo de apresentador (avatar ou foto falante) via POST /v3/videos
// e faz polling até a conclusão, devolvendo a URL do vídeo.
func (c *Client) HeygenGenerateAvatar(ctx context.Context, req HeygenAvatarReq) (string, error) {
	if c.heygenKey == "" {
		return "", fmt.Errorf("apresentador: motor não configurado")
	}

	body := map[string]any{}

	mode := strings.ToLower(strings.TrimSpace(req.Mode))
	avatarID := strings.TrimSpace(req.AvatarID)
	imageURL := strings.TrimSpace(req.ImageURL)

	if mode == "avatar" || avatarID != "" {
		if avatarID == "" {
			return "", fmt.Errorf("apresentador: avatarId é obrigatório")
		}
		body["type"] = "avatar"
		body["avatar_id"] = avatarID
	} else if imageURL != "" {
		body["type"] = "image"
		body["image"] = map[string]any{
			"type": "url",
			"url":  imageURL,
		}
	} else {
		return "", fmt.Errorf("apresentador: informe um avatar ou uma imagem")
	}

	if audioURL := strings.TrimSpace(req.AudioURL); audioURL != "" {
		body["audio_url"] = audioURL
	} else {
		script := strings.TrimSpace(req.Script)
		if script == "" {
			return "", fmt.Errorf("apresentador: informe o roteiro ou um áudio")
		}
		body["script"] = script
		if voiceID := strings.TrimSpace(req.VoiceID); voiceID != "" {
			body["voice_id"] = voiceID
		}
	}

	if eng := strings.TrimSpace(req.Engine); eng != "" {
		if !isHeygenV3Engine(eng) {
			return "", fmt.Errorf("apresentador: motor inválido")
		}
		body["engine"] = map[string]any{"type": eng}
	}

	if res := strings.TrimSpace(req.Resolution); res != "" {
		body["resolution"] = res
	}

	if mp := strings.TrimSpace(req.MotionPrompt); mp != "" {
		body["motion_prompt"] = mp
	}

	if asp := strings.TrimSpace(req.Aspect); asp != "" {
		body["aspect_ratio"] = mapAspectHeygen(asp)
	}

	taskID, err := c.heygenSubmitVideo(ctx, body)
	if err != nil {
		return "", err
	}

	return c.heygenPollVideo(ctx, taskID, 150, c.heygenInterval())
}

// HeygenTranslateVideo traduz/dubla um vídeo via POST /v3/video-translations e faz polling até concluir.
func (c *Client) HeygenTranslateVideo(ctx context.Context, req HeygenTranslateReq) (HeygenTranslateResult, error) {
	if c.heygenKey == "" {
		return HeygenTranslateResult{}, fmt.Errorf("dublagem: motor não configurado")
	}
	videoURL := strings.TrimSpace(req.VideoURL)
	if videoURL == "" {
		return HeygenTranslateResult{}, fmt.Errorf("dublagem: vídeo de origem é obrigatório")
	}
	outputLang := strings.TrimSpace(req.OutputLanguage)
	if outputLang == "" {
		return HeygenTranslateResult{}, fmt.Errorf("dublagem: idioma de destino é obrigatório")
	}

	mode := strings.TrimSpace(req.Mode)
	if mode == "" {
		mode = "speed"
	}

	body := map[string]any{
		"video": map[string]any{
			"type": "url",
			"url":  videoURL,
		},
		"output_languages": []string{outputLang},
		"mode":             mode,
		"title":            strings.TrimSpace(req.Title),
	}

	raw, err := json.Marshal(body)
	if err != nil {
		return HeygenTranslateResult{}, fmt.Errorf("dublagem: erro ao montar requisição: %w", err)
	}

	httpReq, err := http.NewRequestWithContext(ctx, http.MethodPost, c.heygenBaseURL()+"/v3/video-translations", bytes.NewReader(raw))
	if err != nil {
		return HeygenTranslateResult{}, fmt.Errorf("dublagem: falha ao preparar envio: %w", err)
	}
	httpReq.Header.Set("X-Api-Key", c.heygenKey)
	httpReq.Header.Set("Content-Type", "application/json")
	httpReq.Header.Set("Accept", "application/json")

	resp, err := c.heygenHTTP.Do(httpReq)
	if err != nil {
		return HeygenTranslateResult{}, fmt.Errorf("dublagem: erro no envio: %w", err)
	}
	defer resp.Body.Close()

	if resp.StatusCode >= 400 {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return HeygenTranslateResult{}, fmt.Errorf("dublagem: envio http %d: %s", resp.StatusCode, sanitizeProviderErr(string(b)))
	}

	var submitResp struct {
		Data struct {
			VideoTranslationIDs []string `json:"video_translation_ids"`
			VideoTranslationID  string   `json:"video_translation_id"`
			ID                  string   `json:"id"`
		} `json:"data"`
	}
	if err := json.NewDecoder(resp.Body).Decode(&submitResp); err != nil {
		return HeygenTranslateResult{}, fmt.Errorf("dublagem: resposta inválida no envio")
	}

	var translationID string
	if len(submitResp.Data.VideoTranslationIDs) > 0 {
		translationID = strings.TrimSpace(submitResp.Data.VideoTranslationIDs[0])
	}
	if translationID == "" {
		translationID = strings.TrimSpace(submitResp.Data.VideoTranslationID)
	}
	if translationID == "" {
		translationID = strings.TrimSpace(submitResp.Data.ID)
	}
	if translationID == "" {
		return HeygenTranslateResult{}, fmt.Errorf("dublagem: envio sem identificador de tarefa")
	}

	return c.heygenPollTranslation(ctx, translationID, 150, c.heygenInterval())
}

func (c *Client) heygenPollTranslation(ctx context.Context, translationID string, maxPolls int, interval time.Duration) (HeygenTranslateResult, error) {
	endpoint := c.heygenBaseURL() + "/v3/video-translations/" + translationID
	for i := 0; i < maxPolls; i++ {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, endpoint, nil)
		if err == nil {
			req.Header.Set("X-Api-Key", c.heygenKey)
			req.Header.Set("Accept", "application/json")
			if resp, err := c.heygenHTTP.Do(req); err == nil {
				if resp.StatusCode >= 400 && resp.StatusCode < 500 && resp.StatusCode != http.StatusTooManyRequests {
					b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
					resp.Body.Close()
					return HeygenTranslateResult{}, fmt.Errorf("dublagem: consulta http %d: %s", resp.StatusCode, sanitizeProviderErr(string(b)))
				}
				var d heygenTranslationStatusResp
				dErr := json.NewDecoder(resp.Body).Decode(&d)
				resp.Body.Close()
				if dErr == nil {
					switch strings.ToLower(strings.TrimSpace(d.Data.Status)) {
					case "completed", "success":
						u := strings.TrimSpace(d.Data.URL)
						if u == "" {
							u = strings.TrimSpace(d.Data.VideoURL)
						}
						if u == "" {
							return HeygenTranslateResult{}, fmt.Errorf("dublagem: concluída sem resultado")
						}
						return HeygenTranslateResult{
							VideoURL: u,
							SrtURL:   strings.TrimSpace(d.Data.SrtCaptionURL),
							VttURL:   strings.TrimSpace(d.Data.VttCaptionURL),
						}, nil
					case "failed", "cancelled", "error":
						msg := strings.TrimSpace(d.Data.FailureMessage)
						if msg == "" {
							msg = strings.TrimSpace(d.Data.Message)
						}
						if msg == "" {
							msg = strings.TrimSpace(d.Data.FailureCode)
						}
						if msg == "" {
							msg = "dublagem falhou"
						}
						return HeygenTranslateResult{}, fmt.Errorf("dublagem: %s", sanitizeProviderErr(msg))
					}
				}
			}
		}

		select {
		case <-ctx.Done():
			return HeygenTranslateResult{}, ctx.Err()
		case <-time.After(interval):
		}
	}

	return HeygenTranslateResult{}, fmt.Errorf("dublagem: tempo esgotado após %d verificações", maxPolls)
}

// HeygenVideo — gera 1 clipe (t2v ou i2v) usando o HeyGen Video 1 (/v3/models/videos).
//
// Contrato (doc oficial developers.heygen.com, conferida em 2026-12-11): `duration` inteiro de 5 a
// 30 s (omitido = 5), `resolution` 480p|768p|1080p|2k (1080p/2k só em 16:9 ou 9:16) e, no
// image_to_video, a imagem em `image: {type:"url", url}`. A resolução fica em 768p (o preço do
// catálogo é o de 768p: US$ 0,035/s).
func (c *Client) HeygenVideo(ctx context.Context, model, prompt, aspect, duration string, imageURLs []string) (string, error) {
	if c.heygenKey == "" {
		return "", fmt.Errorf("vídeo: motor não configurado")
	}

	var firstFrame string
	for _, u := range imageURLs {
		if s := strings.TrimSpace(u); s != "" {
			firstFrame = s
			break
		}
	}

	// Avatar/lip-sync é outro produto: sem foto ele NÃO vira um clipe do Video 1 (o cliente pediu
	// um apresentador e pagaria por uma cena qualquer).
	if strings.Contains(model, "avatar") {
		if firstFrame == "" {
			return "", fmt.Errorf("vídeo: o apresentador precisa de uma foto do rosto")
		}
		return c.HeygenLipSync(ctx, model, firstFrame, "")
	}

	body := heygenVideoBody(prompt, aspect, duration, firstFrame)

	taskID, err := c.heygenSubmitModelVideo(ctx, body)
	if err != nil {
		return "", err
	}

	return c.heygenPollModelVideo(ctx, taskID, 150, c.heygenInterval())
}

// heygenVideoBody — corpo do Video 1 (separado para teste).
func heygenVideoBody(prompt, aspect, duration, firstFrame string) map[string]any {
	body := map[string]any{
		"model":        "heygen-video-1",
		"mode":         "text_to_video",
		"prompt":       prompt,
		"aspect_ratio": mapAspectHeygen(aspect),
		"resolution":   "768p",
		"duration":     heygenDuracao(duration),
	}
	if firstFrame != "" {
		body["mode"] = "image_to_video"
		body["image"] = map[string]any{"type": "url", "url": firstFrame}
	}
	return body
}

// heygenDuracao — "5", "10s", "8.0" → inteiro preso a 5..30 (vazio ou inválido = 5).
func heygenDuracao(d string) int {
	d = strings.TrimSuffix(strings.TrimSpace(strings.ToLower(d)), "s")
	f, err := strconv.ParseFloat(d, 64)
	if err != nil || f <= 0 {
		return 5
	}
	n := int(math.Round(f))
	if n < 5 {
		return 5
	}
	if n > 30 {
		return 30
	}
	return n
}

// HeygenLipSync — clipe com a boca sincronizada com a fala (imagem + áudio) via HeyGen Videos (POST /v3/videos).
func (c *Client) HeygenLipSync(ctx context.Context, model, imageURL, audioURL string) (string, error) {
	if c.heygenKey == "" {
		return "", fmt.Errorf("vídeo: motor não configurado")
	}
	if strings.TrimSpace(imageURL) == "" {
		return "", fmt.Errorf("vídeo: fala sincronizada exige imagem")
	}

	body := map[string]any{
		"type": "image",
		"image": map[string]any{
			"type": "url",
			"url":  imageURL,
		},
	}

	if strings.TrimSpace(audioURL) != "" {
		body["audio_url"] = audioURL
	}

	if isHeygenV3Engine(model) {
		body["engine"] = map[string]any{"type": strings.TrimSpace(model)}
	}

	taskID, err := c.heygenSubmitVideo(ctx, body)
	if err != nil {
		return "", err
	}

	return c.heygenPollVideo(ctx, taskID, 150, c.heygenInterval())
}

func (c *Client) heygenSubmitModelVideo(ctx context.Context, body map[string]any) (string, error) {
	raw, err := json.Marshal(body)
	if err != nil {
		return "", err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.heygenBaseURL()+"/v3/models/videos", bytes.NewReader(raw))
	if err != nil {
		return "", err
	}
	req.Header.Set("X-Api-Key", c.heygenKey)
	req.Header.Set("Content-Type", "application/json")

	resp, err := c.heygenHTTP.Do(req)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()

	if resp.StatusCode >= 400 {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return "", fmt.Errorf("vídeo: envio http %d: %s", resp.StatusCode, sanitizeProviderErr(string(b)))
	}

	var d heygenResp
	if err := json.NewDecoder(resp.Body).Decode(&d); err != nil {
		return "", err
	}

	id := d.Data.VideoID
	if id == "" {
		id = d.Data.ID
	}
	if id == "" {
		return "", fmt.Errorf("vídeo: envio sem identificador de tarefa")
	}

	return id, nil
}

func (c *Client) heygenPollModelVideo(ctx context.Context, videoID string, maxPolls int, interval time.Duration) (string, error) {
	url := c.heygenBaseURL() + "/v3/models/videos/" + videoID
	for i := 0; i < maxPolls; i++ {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
		if err == nil {
			req.Header.Set("X-Api-Key", c.heygenKey)
			if resp, err := c.heygenHTTP.Do(req); err == nil {
				var d heygenStatusResp
				dErr := json.NewDecoder(resp.Body).Decode(&d)
				resp.Body.Close()
				if dErr == nil {
					switch strings.ToLower(d.Data.Status) {
					case "completed":
						if u := strings.TrimSpace(d.Data.VideoURL); u != "" {
							return u, nil
						}
						if u := strings.TrimSpace(d.Data.URL); u != "" {
							return u, nil
						}
						return "", fmt.Errorf("vídeo: concluído sem resultado")
					case "failed", "cancelled", "error":
						msg := d.Data.FailureMessage
						if msg == "" {
							msg = d.Data.FailureCode
						}
						if msg == "" {
							msg = "geração falhou"
						}
						return "", fmt.Errorf("vídeo: %s", sanitizeProviderErr(msg))
					}
				}
			}
		}

		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(interval):
		}
	}

	return "", fmt.Errorf("vídeo: tempo esgotado após %d verificações", maxPolls)
}

func (c *Client) heygenSubmitVideo(ctx context.Context, body map[string]any) (string, error) {
	raw, err := json.Marshal(body)
	if err != nil {
		return "", err
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.heygenBaseURL()+"/v3/videos", bytes.NewReader(raw))
	if err != nil {
		return "", err
	}
	req.Header.Set("X-Api-Key", c.heygenKey)
	req.Header.Set("Content-Type", "application/json")

	resp, err := c.heygenHTTP.Do(req)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()

	if resp.StatusCode >= 400 {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 512))
		return "", fmt.Errorf("vídeo: envio http %d: %s", resp.StatusCode, sanitizeProviderErr(string(b)))
	}

	var d heygenResp
	if err := json.NewDecoder(resp.Body).Decode(&d); err != nil {
		return "", err
	}

	id := d.Data.VideoID
	if id == "" {
		id = d.Data.ID
	}
	if id == "" {
		return "", fmt.Errorf("vídeo: envio sem identificador de tarefa")
	}

	return id, nil
}

func (c *Client) heygenPollVideo(ctx context.Context, videoID string, maxPolls int, interval time.Duration) (string, error) {
	url := c.heygenBaseURL() + "/v3/videos/" + videoID
	for i := 0; i < maxPolls; i++ {
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
		if err == nil {
			req.Header.Set("X-Api-Key", c.heygenKey)
			if resp, err := c.heygenHTTP.Do(req); err == nil {
				var d heygenStatusResp
				dErr := json.NewDecoder(resp.Body).Decode(&d)
				resp.Body.Close()
				if dErr == nil {
					switch strings.ToLower(d.Data.Status) {
					case "completed":
						if u := strings.TrimSpace(d.Data.VideoURL); u != "" {
							return u, nil
						}
						if u := strings.TrimSpace(d.Data.URL); u != "" {
							return u, nil
						}
						return "", fmt.Errorf("vídeo: concluído sem resultado")
					case "failed", "cancelled", "error":
						msg := d.Data.FailureMessage
						if msg == "" {
							msg = d.Data.FailureCode
						}
						if msg == "" {
							msg = "geração falhou"
						}
						return "", fmt.Errorf("vídeo: %s", sanitizeProviderErr(msg))
					}
				}
			}
		}

		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(interval):
		}
	}

	return "", fmt.Errorf("vídeo: tempo esgotado após %d verificações", maxPolls)
}

// sanitizeProviderErr remove referências ao nome do provedor em mensagens de erro retornadas pela API (white-label).
func sanitizeProviderErr(s string) string {
	s = strings.TrimSpace(s)
	if s == "" {
		return "erro inesperado"
	}
	replacer := strings.NewReplacer(
		"HeyGen", "provedor",
		"Heygen", "provedor",
		"heygen", "provedor",
		"HEYGEN", "provedor",
	)
	return replacer.Replace(s)
}

type heygenResp struct {
	Data struct {
		VideoID string `json:"video_id"`
		ID      string `json:"id"`
		Status  string `json:"status"`
	} `json:"data"`
	Error struct {
		Code    string `json:"code"`
		Message string `json:"message"`
	} `json:"error"`
}

type heygenStatusResp struct {
	Data struct {
		Status         string `json:"status"`
		VideoURL       string `json:"video_url"`
		URL            string `json:"url"`
		FailureCode    string `json:"failure_code"`
		FailureMessage string `json:"failure_message"`
	} `json:"data"`
}

type heygenTranslationStatusResp struct {
	Data struct {
		Status         string `json:"status"`
		URL            string `json:"url"`
		VideoURL       string `json:"video_url"`
		SrtCaptionURL  string `json:"srt_caption_url"`
		VttCaptionURL  string `json:"vtt_caption_url"`
		FailureCode    string `json:"failure_code"`
		FailureMessage string `json:"failure_message"`
		Message        string `json:"message"`
	} `json:"data"`
}

func mapAspectHeygen(aspect string) string {
	switch aspect {
	case "16:9":
		return "16:9"
	case "9:16":
		return "9:16"
	default:
		return "9:16"
	}
}
