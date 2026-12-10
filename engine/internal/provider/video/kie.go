// kie.go — geração de VÍDEO via KIE.ai (agregador). Mesma API por TAREFA da imagem: createTask
// (async) + poll recordInfo até o estado final, Bearer auth. SCHEMA-DRIVEN: cada modelo carrega seu
// KieVideoSpec (vindo do catálogo gen_models.capabilities.kie) porque a KIE não padroniza o input —
// assim um modelo de vídeo novo é só uma linha no catálogo (zero rebuild). Vídeo é LENTO (minutos):
// o budget de poll é grande. White-label: erros não citam "KIE". (Espelha image/kie.go.)
package video

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strconv"
	"time"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

const kieBase = "https://api.kie.ai/api/v1/jobs"

// KieVideoSpec — COMO montar o input do createTask de um modelo de vídeo KIE. A KIE não padroniza
// NADA entre famílias: o nome E o TIPO de cada campo variam (duração string vs int; refs array vs
// string singular; t2v e i2v às vezes são model strings DIFERENTES). Por isso o spec é granular e
// vem do catálogo (gen_models.capabilities.kie) — modelo novo = uma linha, zero rebuild.
type KieVideoSpec struct {
	ModelI2V    string `json:"model_i2v"`     // variante i2v do modelo (Kling Turbo/Wan têm strings separados); usada quando há imagem. "" = mesmo model serve t2v+i2v
	AspectField string `json:"aspect_field"`  // campo do aspecto (aspect_ratio); "" = não envia (i2v puro herda da imagem)
	NoAspectI2V bool   `json:"no_aspect_i2v"` // true = NÃO manda o aspecto no i2v (a variante deriva da imagem e REJEITA ratio explícito). Wan 2.7: 422 "ratio is not supported for image-to-video". Só p/ modelo com AspectField preenchido (o t2v precisa dele)
	RefsField   string `json:"refs_field"`    // campo da imagem-base i2v (image_urls|first_frame_url|image_url); "" = só t2v
	RefsSingle  bool   `json:"refs_single"`   // true = manda a 1ª URL como STRING (Seedance/Wan/Hailuo); false = ARRAY (Kling)
	// RefsMax — TETO de imagens-referência DESTE modelo (o teto do agregador é 5, mas o modelo
	// pode aceitar menos: o seedance-1.5-pro do vid-economico recusa a 3ª com "expected at most
	// one last frame image content but got 2 instead"). O valor já viajava no capabilities.kie do
	// catálogo desde 2026-07-29 e era DESCARTADO aqui (o campo não existia no struct) — o corte
	// só acontecia no console. 0/ausente = sem teto próprio (comportamento histórico).
	RefsMax        int            `json:"refs_max"`
	DurationField  string         `json:"duration_field"`  // campo da duração; "" = não envia
	DurationString bool           `json:"duration_string"` // true = duração como STRING (Kling/Hailuo); false = INT (Seedance/Wan)
	Extra          map[string]any `json:"extra"`           // campos fixos obrigatórios (ex {"resolution":"720p","mode":"pro"})
	// MultiPromptField — campo do modo MULTI_SHOTS (Kling): array de cortes numa ÚNICA task,
	// cada um com seu prompt (validado com geração real: 2 cortes, total ≤15s, só 1º frame — sem
	// controle de último frame). "" = modelo sem suporte (Filme rápido some da UI).
	MultiPromptField string `json:"multi_prompt_field"`
	// AudioField — campo da URL de ÁUDIO nos modelos de LIP SYNC (talking-head: imagem +
	// áudio → vídeo com a boca sincronizada; ex OmniHuman "audio_url"). "" = modelo não é de
	// lip sync (KieLipSync recusa). RefsField é reusado como o campo da imagem-retrato.
	AudioField string `json:"audio_field"`
}

// aspectKieVideo — proporção aceita pelos modelos de vídeo KIE. Passa o aspecto interno quando
// suportado; senão "16:9" (padrão seguro). Vídeo costuma aceitar só 16:9|9:16|1:1.
func aspectKieVideo(aspect string) string {
	switch aspect {
	case "9:16", "16:9", "1:1":
		return aspect
	default:
		return "16:9"
	}
}

// PingKie — valida a chave do KIE.ai sem gerar mídia: GET no saldo de crédito da conta.
func (c *Client) PingKie(ctx context.Context) error {
	if c.kieKey == "" {
		return fmt.Errorf("sem chave kie")
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "https://api.kie.ai/api/v1/chat/credit", nil)
	if err != nil {
		return err
	}
	req.Header.Set("Authorization", "Bearer "+c.kieKey)
	resp, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		b, _ := io.ReadAll(io.LimitReader(resp.Body, 200))
		return fmt.Errorf("kie credit http %d: %s", resp.StatusCode, string(b))
	}
	return nil
}

// KieVideo — gera vídeo via KIE: createTask + poll. `model` = id do market KIE. imageURLs não-vazio +
// RefsField definido = i2v (anima a imagem). Retorna a URL efêmera; o caller persiste no S3.
func (c *Client) KieVideo(ctx context.Context, model, prompt, aspect, duration string, imageURLs []string, spec KieVideoSpec) (string, error) {
	if c.kieKey == "" {
		return "", fmt.Errorf("kie: sem chave")
	}
	if model == "" {
		return "", fmt.Errorf("kie: sem model")
	}
	model, input := buildKieVideoInput(model, prompt, aspect, duration, imageURLs, spec)
	taskID, err := c.kieSubmit(ctx, model, input)
	if err != nil {
		return "", err
	}
	// Budget de poll folgado (vídeo leva minutos): 110×6s ≈ 11 min.
	return c.kiePoll(ctx, taskID, 110, 6*time.Second)
}

// MultiShot — UM corte do modo multi_shots (Kling): prompt (máx 500 chars na doc oficial) +
// duração daquele corte (1-12s, doc oficial). A soma dos cortes é a duração TOTAL do vídeo.
type MultiShot struct {
	Prompt   string
	Duration int // segundos, 1-12 (clampado em DistributeShotDurations)
}

// DistributeShotDurations — divide totalSeconds (3-15, limite documentado) em len(prompts)
// cortes o mais igual possível (resto vai pros últimos cortes), cada um clampado a 1-12s —
// evita inconsistência entre a duração TOTAL enviada e a soma dos cortes individuais.
func DistributeShotDurations(prompts []string, totalSeconds int) []MultiShot {
	n := len(prompts)
	if n == 0 {
		return nil
	}
	if totalSeconds < n {
		totalSeconds = n // mínimo 1s por corte
	}
	base, rem := totalSeconds/n, totalSeconds%n
	out := make([]MultiShot, n)
	for i, p := range prompts {
		d := base
		if i >= n-rem { // resto nos ÚLTIMOS cortes
			d++
		}
		if d < 1 {
			d = 1
		}
		if d > 12 {
			d = 12
		}
		out[i] = MultiShot{Prompt: clipRunes(p, 500), Duration: d} // 500 chars = limite documentado por corte
	}
	return out
}

// clipRunes — trunca s em no máximo n runas (evita cortar caractere UTF-8 no meio).
func clipRunes(s string, n int) string {
	r := []rune(s)
	if len(r) <= n {
		return s
	}
	return string(r[:n])
}

// KieVideoMultiShots — gera um filme de MÚLTIPLOS CORTES numa ÚNICA task (Kling multi_prompt,
// doc oficial: até 5 cortes, cada um com prompt+duration 1-12s, total 3-15s, exige
// multi_shots:true no input — quando ligado, o campo `prompt` de topo é ignorado pela KIE):
// mais barato e mais coeso do que encadear N gerações — o próprio modelo corta entre os prompts.
// imageURL = ÚNICA referência (1º frame apenas; o modo não aceita último frame). Retorna a URL
// efêmera; o caller persiste no S3.
func (c *Client) KieVideoMultiShots(ctx context.Context, model string, shots []MultiShot, aspect, imageURL string, spec KieVideoSpec) (string, error) {
	if c.kieKey == "" {
		return "", fmt.Errorf("kie: sem chave")
	}
	if model == "" {
		return "", fmt.Errorf("kie: sem model")
	}
	if spec.MultiPromptField == "" {
		return "", fmt.Errorf("filme rápido: este modelo não suporta múltiplos cortes numa geração")
	}
	if len(shots) < 2 {
		return "", fmt.Errorf("filme rápido: exige ao menos 2 cortes")
	}
	taskID, err := c.kieSubmit(ctx, model, buildKieMultiShotsInput(shots, aspect, imageURL, spec))
	if err != nil {
		return "", err
	}
	return c.kiePoll(ctx, taskID, 110, 6*time.Second)
}

// buildKieMultiShotsInput — monta o input do createTask do modo multi_shots conforme o SPEC.
// Pura (sem I/O) p/ ser testável — espelha buildKieVideoInput. Contrato da doc oficial:
// multi_shots:true ATIVA o modo (sem isso a KIE ignora multi_prompt e trata como prompt
// único); cada corte leva prompt+duration; máximo 5 cortes; duração de topo = soma dos cortes.
func buildKieMultiShotsInput(shots []MultiShot, aspect, imageURL string, spec KieVideoSpec) map[string]any {
	if len(shots) > 5 {
		shots = shots[:5] // "até 5 shots" — limite documentado
	}
	total := 0
	multi := make([]map[string]any, 0, len(shots))
	for _, sh := range shots {
		multi = append(multi, map[string]any{"prompt": sh.Prompt, "duration": sh.Duration})
		total += sh.Duration
	}
	// Extra vem PRIMEIRO: o catálogo do Kling embute `multi_shots:false` e `multi_prompt:[]`
	// como defaults do modo NORMAL — se o Extra fosse aplicado DEPOIS, ele desligaria o modo
	// (sobrescrevendo os campos abaixo pra false/[]). Ordem certa: Extra → campos do modo
	// multi_shots por cima, pra que multi_shots:true e o array de cortes SEMPRE vençam.
	input := map[string]any{}
	for k, v := range spec.Extra {
		input[k] = v
	}
	input["prompt"] = shots[0].Prompt
	input["multi_shots"] = true
	input[spec.MultiPromptField] = multi
	if spec.AspectField != "" {
		input[spec.AspectField] = aspectKieVideo(aspect)
	}
	if spec.DurationField != "" {
		// duração TOTAL = soma dos cortes (consistente com o multi_prompt) — Kling usa string.
		if spec.DurationString {
			input[spec.DurationField] = strconv.Itoa(total)
		} else {
			input[spec.DurationField] = total
		}
	}
	if imageURL != "" && spec.RefsField != "" {
		if spec.RefsSingle {
			input[spec.RefsField] = imageURL
		} else {
			input[spec.RefsField] = []string{imageURL}
		}
	}
	return input
}

// buildKieVideoInput — resolve o model string efetivo (variante i2v quando há imagem) e monta o input
// do createTask conforme o SPEC, no TIPO certo de cada campo. Pura (sem I/O) p/ ser testável.
func buildKieVideoInput(model, prompt, aspect, duration string, imageURLs []string, spec KieVideoSpec) (string, map[string]any) {
	i2v := len(imageURLs) > 0
	// Modelos cuja variante i2v é um model string SEPARADO (Kling Turbo, Wan): troca quando há imagem.
	if i2v && spec.ModelI2V != "" {
		model = spec.ModelI2V
	}
	// prompt sempre; aspecto/duração/refs só nos campos que ESTE modelo espera, no TIPO que espera;
	// mais os campos fixos obrigatórios (Extra).
	input := map[string]any{"prompt": prompt}
	// O aspecto vai só onde é aceito: a variante i2v de alguns modelos deriva o ratio da imagem
	// e REJEITA o campo (Wan 2.7 → 422 "ratio is not supported for image-to-video"), enquanto o
	// t2v do MESMO modelo exige. Por isso o flag é por-modelo e não "sempre que i2v".
	if spec.AspectField != "" && !(i2v && spec.NoAspectI2V) {
		input[spec.AspectField] = aspectKieVideo(aspect)
	}
	if spec.DurationField != "" && duration != "" {
		if spec.DurationString {
			input[spec.DurationField] = duration // string ('6'/'10')
		} else if d, err := strconv.Atoi(duration); err == nil {
			input[spec.DurationField] = d // int (5/8)
		}
	}
	for k, v := range spec.Extra {
		input[k] = v
	}
	if i2v && spec.RefsField != "" {
		if spec.RefsSingle {
			input[spec.RefsField] = imageURLs[0] // string singular (first_frame_url|image_url)
		} else {
			// Corta no teto DO MODELO (refs_max do catálogo) em vez de deixar o excedente chegar
			// ao provedor e voltar 422 — falha cara: cada tentativa é retentada 3× e a cena volta
			// sem vídeo. Sem refs_max declarado, manda tudo (comportamento histórico).
			refs := imageURLs
			if spec.RefsMax > 0 && len(refs) > spec.RefsMax {
				refs = refs[:spec.RefsMax]
			}
			input[spec.RefsField] = refs // array (image_urls)
		}
	}
	return model, input
}

// KieLipSync — LIP SYNC (talking-head): gera um clipe onde a boca do personagem sincroniza com
// o áudio. createTask {model, input:{<RefsField>:imageURL, <AudioField>:audioURL, ...Extra}} +
// poll. `imageURL` = retrato do personagem que fala; `audioURL` = a fala (TTS). A duração do
// clipe é ditada pelo áudio (o modelo decide). Retorna a URL efêmera; o caller persiste no S3.
func (c *Client) KieLipSync(ctx context.Context, model, imageURL, audioURL string, spec KieVideoSpec) (string, error) {
	if c.kieKey == "" {
		return "", fmt.Errorf("kie: sem chave")
	}
	if model == "" {
		return "", fmt.Errorf("lip sync: sem modelo")
	}
	if spec.AudioField == "" || spec.RefsField == "" {
		return "", fmt.Errorf("lip sync: modelo sem campos de imagem/áudio")
	}
	if imageURL == "" || audioURL == "" {
		return "", fmt.Errorf("lip sync: imagem e áudio são obrigatórios")
	}
	taskID, err := c.kieSubmit(ctx, model, buildKieLipSyncInput(imageURL, audioURL, spec))
	if err != nil {
		return "", err
	}
	return c.kiePoll(ctx, taskID, 110, 6*time.Second)
}

// buildKieLipSyncInput — monta o input do createTask de lip sync conforme o SPEC. Pura (sem I/O)
// p/ ser testável. Extra (ex resolução) vem primeiro; a imagem (RefsField) e o áudio (AudioField)
// por cima. A imagem vai como STRING singular (retrato único).
func buildKieLipSyncInput(imageURL, audioURL string, spec KieVideoSpec) map[string]any {
	input := map[string]any{}
	for k, v := range spec.Extra {
		input[k] = v
	}
	input[spec.RefsField] = imageURL
	input[spec.AudioField] = audioURL
	return input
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
		err := fmt.Errorf("kie createTask http %d: %s", resp.StatusCode, string(b))
		// 402 "Credits insufficient" (caso real 2026-07-18: horas de i2v falhando) → Quota.
		if gerr.IsQuotaBody(resp.StatusCode, string(b)) {
			return "", gerr.WrapQuota(err)
		}
		return "", err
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
		err := fmt.Errorf("kie: sem taskId no resultado (code %d: %s)", s.Code, s.Msg)
		// A KIE também recusa por saldo com HTTP 200 e o motivo só no msg — daí checar o corpo
		// decodificado, não só o status.
		if gerr.IsQuotaBody(s.Code, s.Msg) {
			return "", gerr.WrapQuota(err)
		}
		return "", err
	}
	return s.Data.TaskID, nil
}

// kiePoll — GET recordInfo?taskId= até state final. success → resultJson.resultUrls[0]; fail → erro.
// 1º poll IMEDIATO (sem espera morta); a espera fica entre polls (back-off fixo).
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
		select {
		case <-ctx.Done():
			return "", ctx.Err()
		case <-time.After(interval):
		}
	}
	return "", fmt.Errorf("kie: timeout após %d polls", maxPolls)
}
