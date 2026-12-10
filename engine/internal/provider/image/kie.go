// kie.go — geração de imagem via KIE.ai (agregador de modelos). API por TAREFA: createTask
// (async) + poll recordInfo até o estado final. Bearer auth. O `model` é o id completo do market
// KIE (ex.: "gpt-image-2-text-to-image" / "...-image-to-image") — o roteamento (content.go) escolhe
// o model conforme t2i/i2i. i2i passa as refs em input.input_urls. White-label: erros não citam "KIE".
package image

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strings"
	"time"
)

const kieBase = "https://api.kie.ai/api/v1/jobs"

// kieChatBase — base do chat/LLM da KIE (OpenAI-compatível). O MODELO vai no PATH:
// /{model}/v1/chat/completions (ex.: gemini-2.5-flash, gpt-5-4, claude-*). Muitos modelos
// disponíveis — dá pra escolher sempre o melhor por config/catálogo.
const kieChatBase = "https://api.kie.ai"

// KieChat — chat/VISION via KIE (OpenAI-compatível). Descreve/analisa uma imagem: o `imageDataURL`
// é um data URL base64 (`data:image/jpeg;base64,...`) — a KIE NÃO baixa do nosso S3 (403), então a
// imagem entra inline. `model` vazio = gemini-2.5-flash (barato e bom p/ descrição). stream=false →
// resposta única. Retorna choices[0].message.content. White-label: erros não citam "KIE".
func (c *Client) KieChat(ctx context.Context, model, prompt, imageDataURL string) (string, error) {
	var imgs []string
	if imageDataURL != "" {
		imgs = []string{imageDataURL}
	}

	return c.KieChatImages(ctx, model, prompt, imgs)
}

// KieChatImages — a mesma visão, com VÁRIAS imagens na mesma pergunta. Existe porque ler um
// conjunto de referências de marca ("o que estas peças têm em comum?") só funciona com todas no
// mesmo contexto: uma chamada por imagem devolve N leituras isoladas, não um padrão.
func (c *Client) KieChatImages(ctx context.Context, model, prompt string, imageDataURLs []string) (string, error) {
	if c.kieKey == "" {
		return "", fmt.Errorf("análise de imagem: sem chave")
	}
	if strings.TrimSpace(model) == "" {
		model = "gemini-2.5-flash"
	}
	content := []map[string]any{{"type": "text", "text": prompt}}
	for _, u := range imageDataURLs {
		if strings.TrimSpace(u) != "" {
			content = append(content, map[string]any{"type": "image_url", "image_url": map[string]string{"url": u}})
		}
	}
	body, _ := json.Marshal(map[string]any{
		"messages": []map[string]any{{"role": "user", "content": content}},
		"stream":   false,
	})
	req, _ := http.NewRequestWithContext(ctx, http.MethodPost, kieChatBase+"/"+model+"/v1/chat/completions", bytes.NewReader(body))
	req.Header.Set("Authorization", "Bearer "+c.kieKey)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.http.Do(req)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()
	raw, _ := io.ReadAll(resp.Body)
	if resp.StatusCode >= 400 {
		return "", fmt.Errorf("análise de imagem: http %d", resp.StatusCode)
	}
	var d struct {
		Choices []struct {
			Message struct {
				Content string `json:"content"`
			} `json:"message"`
		} `json:"choices"`
	}
	if err := json.Unmarshal(raw, &d); err != nil {
		return "", err
	}
	if len(d.Choices) == 0 || strings.TrimSpace(d.Choices[0].Message.Content) == "" {
		return "", fmt.Errorf("análise de imagem: resposta vazia")
	}

	return strings.TrimSpace(d.Choices[0].Message.Content), nil
}

// KieSpec — descreve COMO montar o input do createTask de um modelo KIE específico. Vem do CATÁLOGO
// (gen_models.capabilities.kie), não hardcoded: a KIE não padroniza o input entre modelos. Assim um
// modelo novo é só uma linha no catálogo (zero rebuild do engine). O engine substitui prompt/aspecto/
// refs e mescla os campos fixos obrigatórios (Extra).
type KieSpec struct {
	AspectField string         `json:"aspect_field"` // campo do aspecto (aspect_ratio|image_size|size); "" = não envia
	RefsField   string         `json:"refs_field"`   // campo das refs i2i (image_input|image_urls|input_urls); "" = sem refs
	Extra       map[string]any `json:"extra"`        // campos obrigatórios fixos do modelo (ex {"quality":"basic"})
	// AspectMap — tradução do aspecto INTERNO ("9:16") pro ENUM próprio do modelo (ex.: Ideogram
	// image_size exige "portrait_16_9"). Chave "*" = fallback p/ aspecto fora do mapa. Vazio = envia
	// o aspecto cru via aspectKie (modelos que aceitam "W:H" direto).
	AspectMap map[string]string `json:"aspect_map"`
}

// aspectKie — aspect_ratio aceito pela KIE. Passa o aspecto interno quando suportado; senão "auto"
// (a KIE decide). Valores aceitos incluem 1:1|3:2|2:3|4:3|3:4|5:4|4:5|16:9|9:16|2:1|1:2|21:9|9:21.
func aspectKie(aspect string) string {
	switch aspect {
	case "9:16", "16:9", "4:3", "3:4", "4:5", "1:1", "3:2", "2:3":
		return aspect
	default:
		return "auto"
	}
}

// mapAspect — valor do campo de aspecto conforme o spec: com AspectMap, traduz o aspecto interno
// pro enum do modelo (fallback "*"; sem match nenhum, cai no cru). Sem mapa = aspectKie (cru).
func mapAspect(aspect string, m map[string]string) string {
	if len(m) > 0 {
		if v, ok := m[aspect]; ok {
			return v
		}
		if v, ok := m["*"]; ok {
			return v
		}
	}
	return aspectKie(aspect)
}

// PingKie — valida a chave SEM gerar mídia paga: um recordInfo de taskId inexistente. Auth ruim
// devolve 401/403; qualquer outra resposta = a chave autentica (a task só não existe). Usado no
// botão "testar chave" do admin.
func (c *Client) PingKie(ctx context.Context) error {
	if c.kieKey == "" {
		return fmt.Errorf("kie: sem chave")
	}
	req, _ := http.NewRequestWithContext(ctx, http.MethodGet, kieBase+"/recordInfo?taskId=ping", nil)
	req.Header.Set("Authorization", "Bearer "+c.kieKey)
	resp, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode == http.StatusUnauthorized || resp.StatusCode == http.StatusForbidden {
		return fmt.Errorf("kie: chave inválida (http %d)", resp.StatusCode)
	}
	return nil
}

// KieImage — gera imagem via KIE: createTask + poll. `model` = id do market KIE (já com o sufixo
// de tarefa). imageURLs não-vazio = i2i (input.input_urls). Retorna a URL efêmera; o caller persiste
// no S3. Erro real é propagado (mascarado a jusante por white-label).
func (c *Client) KieImage(ctx context.Context, model, prompt, aspect, style string, imageURLs []string, spec KieSpec) (string, error) {
	if c.kieKey == "" {
		return "", fmt.Errorf("kie: sem chave")
	}
	if model == "" {
		return "", fmt.Errorf("kie: sem model")
	}
	// Monta o input conforme o SPEC do modelo: prompt sempre (com estilo, igual MinimaxImage);
	// aspecto e refs só nos campos que ESTE modelo espera; mais os campos fixos obrigatórios (Extra).
	input := map[string]any{"prompt": StyledPrompt(prompt, style)}
	if spec.AspectField != "" {
		input[spec.AspectField] = mapAspect(aspect, spec.AspectMap)
	}
	for k, v := range spec.Extra {
		input[k] = v
	}
	if len(imageURLs) > 0 && spec.RefsField != "" {
		input[spec.RefsField] = imageURLs // i2i: refs no campo que ESTE modelo espera
	}
	taskID, err := c.kieSubmit(ctx, model, input)
	if err != nil {
		return "", err
	}
	// Budget de poll ABAIXO do timeout(360s) do job async (GenerateCharacterJob/StoryImageJob) — deixa
	// margem p/ toEnglishPrompt+createTask+persist, senão um job lento é cortado e estornado mesmo gerando.
	return c.kiePoll(ctx, taskID, 90, 3*time.Second) // 90×3s ≈ 270s
}

// KieEditSpec — como montar o input de um modelo de EDIÇÃO/pós-processamento KIE (upscale, remover
// fundo): o campo onde entra a imagem de ORIGEM + params fixos. Sem prompt/aspecto/estilo. Vem do
// catálogo (gen_models.capabilities.kie), então um modelo novo é só uma linha — zero rebuild.
type KieEditSpec struct {
	ImageField string         `json:"image_field"` // campo da imagem de origem (image|image_url); "" = "image"
	Extra      map[string]any `json:"extra"`       // params fixos opcionais (ex {"upscale_factor":2})
}

// KieEdit — pós-processa UMA imagem via KIE (upscale, remover fundo): createTask {model,
// input:{<ImageField>:url, ...Extra}} + poll. `imageURL` = URL pública (nosso S3 — a KIE baixa,
// igual às refs i2i). Retorna a URL efêmera do resultado; o caller persiste no S3.
func (c *Client) KieEdit(ctx context.Context, model, imageURL string, spec KieEditSpec) (string, error) {
	if c.kieKey == "" {
		return "", fmt.Errorf("kie: sem chave")
	}
	if model == "" {
		return "", fmt.Errorf("kie: sem model")
	}
	if strings.TrimSpace(imageURL) == "" {
		return "", fmt.Errorf("kie: sem imagem de origem")
	}
	field := spec.ImageField
	if field == "" {
		field = "image"
	}
	input := map[string]any{field: imageURL}
	for k, v := range spec.Extra {
		input[k] = v
	}
	taskID, err := c.kieSubmit(ctx, model, input)
	if err != nil {
		return "", err
	}
	return c.kiePoll(ctx, taskID, 90, 3*time.Second) // 90×3s ≈ 270s, abaixo do timeout do job
}

// kieSubmit — POST createTask {model, input}. A KIE embrulha em {code,msg,data:{taskId}}.
func (c *Client) kieSubmit(ctx context.Context, model string, input map[string]any) (string, error) {
	raw, _ := json.Marshal(map[string]any{"model": model, "input": input})
	req, _ := http.NewRequestWithContext(ctx, http.MethodPost, kieBase+"/createTask", bytes.NewReader(raw))
	req.Header.Set("Authorization", "Bearer "+c.kieKey)
	req.Header.Set("Content-Type", "application/json")
	resp, err := c.http.Do(req)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK && resp.StatusCode != http.StatusCreated {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 400))
		return "", fmt.Errorf("kie createTask http %d: %s", resp.StatusCode, string(b))
	}
	var s struct {
		Code int    `json:"code"`
		Msg  string `json:"msg"`
		Data struct {
			TaskID string `json:"taskId"`
		} `json:"data"`
	}
	if err := json.NewDecoder(resp.Body).Decode(&s); err != nil {
		return "", err
	}
	if s.Data.TaskID == "" {
		return "", fmt.Errorf("kie: sem taskId no resultado (code %d: %s)", s.Code, s.Msg)
	}
	return s.Data.TaskID, nil
}

// kiePoll — GET recordInfo?taskId= até state final. success → resultJson.resultUrls[0]; fail → erro.
// O 1º poll é IMEDIATO (sem espera morta); a espera fica entre polls (back-off fixo).
func (c *Client) kiePoll(ctx context.Context, taskID string, maxPolls int, interval time.Duration) (string, error) {
	url := kieBase + "/recordInfo?taskId=" + taskID
	for i := 0; i < maxPolls; i++ {
		req, _ := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
		req.Header.Set("Authorization", "Bearer "+c.kieKey)
		if resp, err := c.http.Do(req); err == nil {
			var st struct {
				Data struct {
					State      string `json:"state"`      // waiting|queuing|generating|success|fail
					ResultJson string `json:"resultJson"` // string JSON: {"resultUrls":[...]}
					FailMsg    string `json:"failMsg"`
				} `json:"data"`
			}
			dErr := json.NewDecoder(resp.Body).Decode(&st)
			resp.Body.Close()
			if dErr == nil {
				switch st.Data.State {
				case "success":
					var r struct {
						ResultUrls []string `json:"resultUrls"`
					}
					if err := json.Unmarshal([]byte(st.Data.ResultJson), &r); err != nil || len(r.ResultUrls) == 0 || r.ResultUrls[0] == "" {
						return "", fmt.Errorf("kie: success sem url")
					}
					return r.ResultUrls[0], nil
				case "fail":
					return "", fmt.Errorf("kie: job falhou: %s", st.Data.FailMsg)
				}
			}
		}
		// espera antes do PRÓXIMO poll (o 1º já rodou — sem latência morta inicial).
		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(interval):
		}
	}
	return "", fmt.Errorf("kie: timeout após %d polls", maxPolls)
}
