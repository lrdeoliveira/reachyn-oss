// omni.go — vídeo PREMIUM com áudio nativo pelo Gemini Omni (Interactions API do Google).
//
// Substitui o Veo 3.1 preview, desligado pelo Google em 22/10/2026 (404 em toda tentativa).
// Contrato lido na documentação oficial em 2026-12-10:
//   - https://ai.google.dev/gemini-api/docs/omni
//   - https://ai.google.dev/gemini-api/docs/models/gemini-omni-flash
//
// O que a doc diz e este arquivo segue:
//   - POST {base}/interactions, header x-goog-api-key, corpo {model, input, response_format}.
//   - A chamada é SÍNCRONA (unária): o vídeo volta na própria resposta, em base64, dentro de
//     steps[].content[] com type "video". O atalho `output_video` é só dos SDKs.
//   - response_format: type "video", aspect_ratio "9:16"|"16:9", resolution "360p"|"720p"|"1080p"|"4k"
//     (default 720p), duration "Ns" com N inteiro de 3 a 15 (default 10; acima de 15 = erro).
//   - i2v: `input` vira lista [{type:image, data, mime_type}, {type:text, text}].
//   - Vídeo acima de 4 MB exige delivery "uri" (+ store=true). Usamos 720p, que segundo a doc
//     cabe no retorno direto; por isso store=false e background=false (o caminho mais rápido).
//   - Preço (720p): 5.792 tokens de saída por segundo a US$12/1M ≈ US$0,07/s.
//
// White-label: nenhuma mensagem de erro daqui cita o provedor ou o modelo; o corpo real da
// resposta só vai para o log do servidor, cortado.
package video

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"io"
	"log"
	"net/http"
	"strings"
	"time"
)

const (
	// OmniModel — id do modelo estável na API (o catálogo do console manda este valor).
	OmniModel = "gemini-omni-1.2-flash"
	// OmniDuracaoMin / OmniDuracaoMax — faixa aceita pela API, em segundos inteiros.
	OmniDuracaoMin = 3
	OmniDuracaoMax = 15
	// omniDuracaoPadrao — usada quando o pedido não traz duração (0). 8 s era a do Veo.
	omniDuracaoPadrao = 8
	// omniResolucao — fixa: acima disso o vídeo passa de 4 MB e a API exige outro modo de entrega.
	omniResolucao = "720p"
	// omniTimeout — a geração é síncrona e leva minutos; o client do pacote (30 s) não serve.
	omniTimeout = 12 * time.Minute
	// omniMaxResposta — teto de leitura do corpo (vídeo em base64 + metadados).
	omniMaxResposta = 64 << 20
)

// IsOmniModel — o model id (ou o slug do catálogo) pede o Gemini Omni?
func IsOmniModel(model string) bool {
	m := strings.ToLower(strings.TrimSpace(model))
	return strings.HasPrefix(m, "gemini-omni") || m == "vid-google-omni"
}

// omniModelID — normaliza o que veio do catálogo para o id da API. Slug ou vazio = modelo estável.
func omniModelID(model string) string {
	m := strings.TrimSpace(model)
	if strings.HasPrefix(strings.ToLower(m), "gemini-omni") {
		return m
	}
	return OmniModel
}

// omniAspecto — a API só aceita 9:16 e 16:9. Retrato (e vazio) vira 9:16; o resto, 16:9.
func omniAspecto(aspect string) string {
	switch strings.TrimSpace(aspect) {
	case "16:9", "21:9", "4:3", "3:2":
		return "16:9"
	case "1:1":
		// Sem quadrado na API: o feed das redes é vertical, então o quadrado vira retrato.
		return "9:16"
	default:
		return "9:16"
	}
}

// WithGoogleBase — troca a base da API do Google (testes com servidor falso). Vazio = oficial.
func (c *Client) WithGoogleBase(base string) *Client {
	c.googleBase = strings.TrimRight(base, "/")
	return c
}

func (c *Client) googleAPI() string {
	if c.googleBase != "" {
		return c.googleBase
	}
	return veoBase
}

func (c *Client) omniClient() *http.Client {
	if c.omniHTTP != nil {
		return c.omniHTTP
	}
	return &http.Client{Timeout: omniTimeout}
}

// baixarImagemRef — baixa a imagem de partida (i2v) para mandar em base64. Erro = não gera:
// quem pediu i2v pediu aquela imagem, e um t2v no lugar seria cobrar pela peça errada.
func (c *Client) baixarImagemRef(ctx context.Context, url string) ([]byte, string, error) {
	dlCtx, cancel := context.WithTimeout(ctx, 20*time.Second)
	defer cancel()
	req, err := http.NewRequestWithContext(dlCtx, http.MethodGet, url, nil)
	if err != nil {
		return nil, "", err
	}
	resp, err := c.http.Do(req)
	if err != nil {
		return nil, "", err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, "", fmt.Errorf("http %d", resp.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(resp.Body, 20<<20))
	if err != nil {
		return nil, "", err
	}
	if len(data) == 0 {
		return nil, "", fmt.Errorf("imagem vazia")
	}
	mime := http.DetectContentType(data)
	if !strings.HasPrefix(mime, "image/") {
		return nil, "", fmt.Errorf("o arquivo de partida não é imagem (%s)", mime)
	}
	return data, mime, nil
}

// omniResposta — só o que interessa da resposta REST (o vídeo vem dentro de steps).
type omniResposta struct {
	Status string `json:"status"`
	Steps  []struct {
		Type    string `json:"type"`
		Content []struct {
			Type     string `json:"type"`
			MimeType string `json:"mime_type"`
			Data     string `json:"data"`
		} `json:"content"`
	} `json:"steps"`
	Error *struct {
		Code    int    `json:"code"`
		Message string `json:"message"`
		Status  string `json:"status"`
	} `json:"error"`
}

// OmniGoogle — gera UM vídeo com áudio nativo. imageURL vazio = t2v; preenchido = i2v (a imagem
// vai junto do texto e o modelo parte dela). durationSec 0 = 8 s; fora de 3..15 = erro ANTES de
// chamar a API (nada é cobrado). Devolve os BYTES do mp4: o caller persiste com PersistBytes.
func (c *Client) OmniGoogle(ctx context.Context, model, prompt, aspect, imageURL string, durationSec int) ([]byte, string, error) {
	if c.googleKey == "" {
		return nil, "", fmt.Errorf("vídeo premium indisponível")
	}
	if durationSec == 0 {
		durationSec = omniDuracaoPadrao
	}
	if durationSec < OmniDuracaoMin || durationSec > OmniDuracaoMax {
		return nil, "", fmt.Errorf("vídeo premium: duração de %d s fora da faixa (%d a %d s)", durationSec, OmniDuracaoMin, OmniDuracaoMax)
	}
	prompt = strings.TrimSpace(prompt)
	if prompt == "" {
		return nil, "", fmt.Errorf("vídeo premium: prompt vazio")
	}

	var input any = prompt
	if imageURL = strings.TrimSpace(imageURL); imageURL != "" {
		data, mime, err := c.baixarImagemRef(ctx, imageURL)
		if err != nil {
			return nil, "", fmt.Errorf("vídeo premium: não foi possível ler a imagem de partida: %w", err)
		}
		input = []map[string]any{
			{"type": "image", "data": base64.StdEncoding.EncodeToString(data), "mime_type": mime},
			{"type": "text", "text": prompt},
		}
	}
	body := map[string]any{
		"model": omniModelID(model),
		"input": input,
		"response_format": map[string]any{
			"type":         "video",
			"aspect_ratio": omniAspecto(aspect),
			"resolution":   omniResolucao,
			"duration":     fmt.Sprintf("%ds", durationSec),
		},
		// Caminho síncrono mais rápido segundo a doc ("Best practices"). store=false: o vídeo
		// não fica guardado no Google para edição em turnos seguintes — não usamos isso.
		"store":      false,
		"background": false,
		"stream":     false,
	}
	raw, _ := json.Marshal(body)
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.googleAPI()+"/interactions", bytes.NewReader(raw))
	if err != nil {
		return nil, "", err
	}
	req.Header.Set(veoAuthHeader, c.googleKey)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.omniClient().Do(req)
	if err != nil {
		// O erro de transporte do Go cita a URL (sem a chave, que vai no header). Mesmo assim
		// não sobe a mensagem crua: o handler mascara, mas aqui já sai neutro.
		log.Printf("omni: falha de rede: %v", err)
		return nil, "", fmt.Errorf("vídeo premium: falha de comunicação com o motor")
	}
	defer resp.Body.Close()
	corpo, err := io.ReadAll(io.LimitReader(resp.Body, omniMaxResposta))
	if err != nil {
		return nil, "", fmt.Errorf("vídeo premium: resposta incompleta")
	}
	if resp.StatusCode != http.StatusOK {
		log.Printf("omni: http %d: %s", resp.StatusCode, clipBody(corpo))
		return nil, "", fmt.Errorf("vídeo premium: o motor recusou o pedido (http %d)", resp.StatusCode)
	}
	var out omniResposta
	if err := json.Unmarshal(corpo, &out); err != nil {
		log.Printf("omni: resposta ilegível: %s", clipBody(corpo))
		return nil, "", fmt.Errorf("vídeo premium: resposta ilegível")
	}
	if out.Error != nil {
		log.Printf("omni: erro no corpo: %d %s %s", out.Error.Code, out.Error.Status, out.Error.Message)
		return nil, "", fmt.Errorf("vídeo premium: geração falhou")
	}
	if out.Status != "" && out.Status != "completed" {
		log.Printf("omni: status %q", out.Status)
		return nil, "", fmt.Errorf("vídeo premium: geração não concluída (%s)", out.Status)
	}
	for _, st := range out.Steps {
		if st.Type != "model_output" {
			continue
		}
		for _, ct := range st.Content {
			if ct.Type != "video" || ct.Data == "" {
				continue
			}
			video, derr := base64.StdEncoding.DecodeString(ct.Data)
			if derr != nil || len(video) == 0 {
				return nil, "", fmt.Errorf("vídeo premium: vídeo corrompido na resposta")
			}
			return video, "mp4", nil
		}
	}
	// Status completed sem vídeo: costuma ser filtro de segurança (a doc diz que prompts que
	// violam a política são bloqueados) ou vídeo grande demais para o retorno direto.
	log.Printf("omni: resposta sem vídeo (status %q, %d steps)", out.Status, len(out.Steps))
	return nil, "", fmt.Errorf("vídeo premium: o motor não devolveu vídeo (pedido pode ter sido bloqueado)")
}
