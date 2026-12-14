// kie.go — MÚSICA via KIE.ai (2026-12-08). A MiniMax fechou a API de música para contas novas
// (status 2153) e o mmx 1.0.31 não tem mais o recurso "music": o KIE (Suno) passou a ser o caminho
// da música na nuvem.
//
// Contrato (docs.kie.ai, conferido ao vivo em 2026-12-08):
//
//	POST {base}/createTask  {model:"ai-music-api/generate", input:{custom_mode:false, instrumental, model, prompt}}
//	     com letra: input:{custom_mode:true, instrumental:false, model, style, title, lyrics}
//	     → {code:200, data:{taskId}}
//	GET  {base}/recordInfo?taskId=…  → {code:200, data:{state: waiting|queuing|generating|success|fail,
//	     resultJson:"{\"data\":[{\"audio_url\":…,\"duration\":…}]}", failMsg}}
//
// Cada pedido devolve 2 variações; usamos a primeira. Os arquivos ficam 14 dias no KIE: quem chama
// persiste no S3. White-label: os erros não citam o provedor.
package music

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"
)

const kieMusicBase = "https://api.kie.ai/api/v1/jobs"

// kieModelos — os modelos de música aceitos hoje. Outro valor (ex.: id antigo do catálogo) vira o padrão.
var kieModelos = map[string]bool{"V6": true, "V6_MINI": true, "V6_WILD": true}

const (
	kiePadrao      = "V6_MINI"
	kiePromptMax   = 3000
	kieLyricsMax   = 5000
	kieStyleMax    = 1000
	kieTituloMax   = 80
	kieEspera      = 6 * time.Minute
	kieIntervaloMs = 5000
)

// WithKie — liga a música pelo KIE. Chave vazia = desligado.
func (c *Client) WithKie(key string) *Client {
	c.kieKey = strings.TrimSpace(key)
	if c.kieBase == "" {
		c.kieBase = kieMusicBase
	}
	return c
}

// PelaKie diz se a música sai pelo KIE (chave configurada).
func (c *Client) PelaKie() bool { return c.kieKey != "" }

// KieMusic gera UMA faixa e devolve a URL do mp3 (válida por 14 dias). instrumental=true → sem voz;
// senão lyrics não-vazio é a letra cantada; vazio = a IA escreve a letra a partir do prompt.
func (c *Client) KieMusic(ctx context.Context, model, prompt, lyrics string, instrumental bool) (string, error) {
	if c.kieKey == "" {
		return "", fmt.Errorf("music: sem chave")
	}
	prompt = strings.TrimSpace(prompt)
	if prompt == "" {
		return "", fmt.Errorf("music: descrição vazia")
	}
	if len([]rune(prompt)) > kiePromptMax {
		prompt = string([]rune(prompt)[:kiePromptMax])
	}
	m := strings.TrimSpace(model)
	if !kieModelos[m] {
		m = kiePadrao
	}
	input := map[string]any{"custom_mode": false, "instrumental": instrumental, "model": m, "prompt": prompt}
	if !instrumental && strings.TrimSpace(lyrics) != "" {
		if len([]rune(lyrics)) > kieLyricsMax {
			return "", fmt.Errorf("music: letra acima de %d caracteres", kieLyricsMax)
		}
		// Letra do cliente = modo personalizado. No automático (custom_mode:false) o serviço ignora
		// `lyrics` e inventa a própria letra: no teste de 2026-12-13 só o modo personalizado cantou a
		// letra pedida (98% das palavras). Nele a descrição vira `style` e o título é obrigatório.
		input = map[string]any{"custom_mode": true, "instrumental": false, "model": m,
			"style": corta(prompt, kieStyleMax), "title": tituloDaFaixa(prompt), "lyrics": lyrics}
	}
	body, _ := json.Marshal(map[string]any{"model": "ai-music-api/generate", "input": input})

	var criado struct {
		Code int    `json:"code"`
		Msg  string `json:"msg"`
		Data struct {
			TaskID string `json:"taskId"`
		} `json:"data"`
	}
	if err := c.kieJSON(ctx, http.MethodPost, c.kieBase+"/createTask", body, &criado); err != nil {
		return "", err
	}
	if criado.Code != 200 || criado.Data.TaskID == "" {
		return "", fmt.Errorf("music: pedido recusado (%d %s)", criado.Code, criado.Msg)
	}

	ctx, cancel := context.WithTimeout(ctx, kieEspera)
	defer cancel()
	for {
		var info struct {
			Code int `json:"code"`
			Data struct {
				State      string `json:"state"`
				ResultJSON string `json:"resultJson"`
				FailMsg    string `json:"failMsg"`
			} `json:"data"`
		}
		err := c.kieJSON(ctx, http.MethodGet, c.kieBase+"/recordInfo?taskId="+url.QueryEscape(criado.Data.TaskID), nil, &info)
		if err == nil {
			switch info.Data.State {
			case "success":
				var res struct {
					Data []struct {
						AudioURL string `json:"audio_url"`
					} `json:"data"`
				}
				if jerr := json.Unmarshal([]byte(info.Data.ResultJSON), &res); jerr != nil {
					return "", fmt.Errorf("music: resultado ilegível")
				}
				for _, f := range res.Data {
					if f.AudioURL != "" {
						return f.AudioURL, nil
					}
				}
				return "", fmt.Errorf("music: resultado sem áudio")
			case "fail":
				if info.Data.FailMsg == "" {
					info.Data.FailMsg = "falhou"
				}
				return "", fmt.Errorf("music: %s", info.Data.FailMsg)
			}
		}
		select {
		case <-ctx.Done():
			return "", fmt.Errorf("music: demorou demais")
		case <-time.After(time.Duration(c.kiePausa()) * time.Millisecond):
		}
	}
}

// kiePausa — intervalo entre consultas (encurtado nos testes).
func (c *Client) kiePausa() int {
	if c.kieIntervalo > 0 {
		return c.kieIntervalo
	}
	return kieIntervaloMs
}

func (c *Client) kieJSON(ctx context.Context, metodo, endereco string, corpo []byte, destino any) error {
	var leitor io.Reader
	if corpo != nil {
		leitor = bytes.NewReader(corpo)
	}
	req, err := http.NewRequestWithContext(ctx, metodo, endereco, leitor)
	if err != nil {
		return err
	}
	req.Header.Set("Authorization", "Bearer "+c.kieKey)
	if corpo != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	httpc := &http.Client{Timeout: 60 * time.Second}
	resp, err := httpc.Do(req)
	if err != nil {
		return fmt.Errorf("music: %w", err)
	}
	defer resp.Body.Close()
	raw, _ := io.ReadAll(io.LimitReader(resp.Body, 4<<20))
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("music: http %d", resp.StatusCode)
	}
	if err := json.Unmarshal(raw, destino); err != nil {
		return fmt.Errorf("music: resposta inválida")
	}
	return nil
}

func corta(s string, max int) string {
	if r := []rune(s); len(r) > max {
		return string(r[:max])
	}
	return s
}

// tituloDaFaixa — o modo personalizado exige título; sai da primeira linha da descrição.
func tituloDaFaixa(prompt string) string {
	t := strings.TrimSpace(strings.SplitN(prompt, "\n", 2)[0])
	t = strings.Trim(corta(t, kieTituloMax), " .,;:")
	if t == "" {
		return "Faixa"
	}
	return t
}
