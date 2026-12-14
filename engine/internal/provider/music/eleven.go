// eleven.go — MÚSICA pelo Eleven Music v2.5 (2026-12-14). Canta a letra do cliente: no teste de
// 2026-12-13 acertou 96% das palavras da letra em PT-BR. Usa a chave ELEVENLABS_API_KEY da narração.
//
// Contrato (elevenlabs.io/docs/api-reference/music/compose-detailed, conferido em 2026-12-14):
//
//	POST {base}/v1/music/detailed?output_format=mp3_44100_128   (header xi-api-key)
//	  letra:  {model_id:"music_v2_5", with_timestamps:true,
//	           composition_plan:{chunks:[{text:"[Verse]\nlinha\nlinha", duration_ms, positive_styles, negative_styles}]}}
//	  sem letra: {model_id, with_timestamps:true, prompt, music_length_ms?, force_instrumental?}
//	→ multipart/mixed: parte application/json {composition_plan, song_metadata,
//	  words_timestamps:[{word,start_ms,end_ms}]} + parte audio/mpeg.
//
// ATENÇÃO: a v2 e a v2.5 usam `chunks`; o formato `sections` é só da music_v1 (sai em 31/01/2027).
// Cada chunk aceita de 3 a 120 s e a v2.5 sempre respeita a duração pedida. Combinado nosso: com letra,
// a faixa inteira tem no máximo 120 s. White-label: os erros não citam o provedor.
package music

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"mime"
	"mime/multipart"
	"net/http"
	"net/url"
	"strings"
	"time"
	"unicode"
)

const elevenBase = "https://api.elevenlabs.io"

// ElevenPadrao — o único modelo usado (a music_v1 está descontinuada).
const ElevenPadrao = "music_v2_5"

const (
	// ElevenLetraMaxSeg — teto combinado da faixa com letra.
	ElevenLetraMaxSeg = 120
	elevenChunkMinMs  = 3000
	elevenChunkMaxMs  = 120000
	elevenBlocoLinhas = 4
	elevenLetraMax    = 5000
	elevenPromptMax   = 2000
	elevenEstiloMax   = 200
)

// Palavra — uma palavra cantada com o tempo em segundos (mesmo formato da narração: word/start/end).
type Palavra struct {
	Word  string  `json:"word"`
	Start float64 `json:"start"`
	End   float64 `json:"end"`
}

// ElevenFaixa — o resultado de uma geração.
type ElevenFaixa struct {
	Audio    []byte
	Palavras []Palavra
}

// ElevenChunk — um trecho do plano de composição.
type ElevenChunk struct {
	Text           string   `json:"text"`
	DurationMs     int      `json:"duration_ms"`
	PositiveStyles []string `json:"positive_styles"`
	NegativeStyles []string `json:"negative_styles,omitempty"`
}

// WithElevenLabs — liga a música pelo Eleven Music. Chave vazia = desligado.
func (c *Client) WithElevenLabs(key string) *Client {
	c.elevenKey = strings.TrimSpace(key)
	if c.elevenBase == "" {
		c.elevenBase = elevenBase
	}
	return c
}

// TemEleven diz se a música pelo Eleven Music está ligada.
func (c *Client) TemEleven() bool { return c.elevenKey != "" }

// EhEleven diz se o modelo pedido (provider_model_id do catálogo) é o Eleven Music.
func EhEleven(model string) bool {
	m := strings.ToLower(strings.TrimSpace(model))
	return strings.HasPrefix(m, "music_v") || strings.HasPrefix(m, "eleven")
}

// elevenEstilos — a descrição vira a lista de estilos (vírgula/linha separa), cada um curto.
func elevenEstilos(prompt string) []string {
	var out []string
	for _, p := range strings.FieldsFunc(prompt, func(r rune) bool { return r == ',' || r == '\n' || r == ';' }) {
		if p = strings.TrimSpace(p); p != "" {
			out = append(out, corta(p, elevenEstiloMax))
		}
		if len(out) == 8 {
			break
		}
	}
	return out
}

// silabas — estimativa de sílabas de um verso (grupos de vogais), só para repartir a duração.
func silabas(s string) int {
	n, dentro := 0, false
	for _, r := range strings.ToLower(s) {
		v := strings.ContainsRune("aeiouáéíóúâêôãõàüy", r)
		if v && !dentro {
			n++
		}
		dentro = v
	}
	return n
}

type secao struct {
	nome   string
	linhas []string
}

func marcador(l string) (string, bool) {
	if len(l) > 2 && strings.HasPrefix(l, "[") && strings.HasSuffix(l, "]") {
		if n := strings.TrimSpace(l[1 : len(l)-1]); n != "" {
			return n, true
		}
	}
	return "", false
}

// secoesDaLetra — separa a letra em seções. Com marcadores ([Verse], [Chorus]…) cada marcador abre
// uma seção; sem marcador, parágrafos (linha em branco) e blocos de ~4 linhas.
func secoesDaLetra(letra string) []secao {
	var marcada []secao
	var solta []string // parágrafos sem marcador, separados por ""
	atual := -1
	for _, bruta := range strings.Split(strings.ReplaceAll(letra, "\r", ""), "\n") {
		l := strings.TrimSpace(bruta)
		if n, ok := marcador(l); ok {
			marcada = append(marcada, secao{nome: n})
			atual = len(marcada) - 1
			continue
		}
		if atual >= 0 {
			if l != "" {
				marcada[atual].linhas = append(marcada[atual].linhas, l)
			}
			continue
		}
		solta = append(solta, l)
	}
	var out []secao
	for _, s := range marcada {
		if len(s.linhas) > 0 {
			out = append(out, s)
		}
	}
	// Linhas antes do 1º marcador (ou letra toda sem marcador).
	var antes []secao
	var par []string
	fecha := func() {
		for len(par) > 0 {
			n := elevenBlocoLinhas
			if len(par) <= n+1 { // sobra de 1 linha fica no bloco anterior
				n = len(par)
			}
			antes = append(antes, secao{linhas: append([]string(nil), par[:n]...)})
			par = par[n:]
		}
	}
	for _, l := range solta {
		if l == "" {
			fecha()
			continue
		}
		par = append(par, l)
	}
	fecha()
	return append(antes, out...)
}

// ElevenPlano monta os chunks da letra. segundos = duração total pedida (0 = estimada pelas sílabas,
// ~3,2 sílabas/s). A duração é repartida pelas seções na proporção das sílabas; cada chunk fica
// entre 3 e 120 s e o total não passa de 120 s (se a letra não couber, devolve erro).
func ElevenPlano(prompt, letra string, segundos int) ([]ElevenChunk, error) {
	secs := secoesDaLetra(letra)
	if len(secs) == 0 {
		return nil, errors.New("music: letra vazia")
	}
	pesos := make([]int, len(secs))
	total := 0
	for i, s := range secs {
		for _, l := range s.linhas {
			pesos[i] += silabas(l)
		}
		if pesos[i] < 1 {
			pesos[i] = 1
		}
		total += pesos[i]
	}
	alvo := segundos * 1000
	if alvo <= 0 {
		alvo = int(float64(total) / 3.2 * 1000)
	}
	// Mínimo do serviço por trecho; sobra de arredondamento vai pro último.
	if min := len(secs) * elevenChunkMinMs; alvo < min {
		alvo = min
	}
	if alvo > ElevenLetraMaxSeg*1000 {
		if segundos > 0 {
			alvo = ElevenLetraMaxSeg * 1000
		} else {
			return nil, fmt.Errorf("music: a letra não cabe em %d s; encurte", ElevenLetraMaxSeg)
		}
	}
	// Reparte: primeiro o mínimo de cada trecho, depois o resto proporcional aos pesos.
	durs := make([]int, len(secs))
	resto := alvo - len(secs)*elevenChunkMinMs
	soma := 0
	for i := range secs {
		durs[i] = elevenChunkMinMs + resto*pesos[i]/total
		soma += durs[i]
	}
	durs[len(durs)-1] += alvo - soma
	for i := range durs {
		if durs[i] > elevenChunkMaxMs {
			durs[i] = elevenChunkMaxMs
		}
	}
	pos := elevenEstilos(prompt)
	if len(pos) == 0 {
		pos = []string{"song"}
	}
	var chunks []ElevenChunk
	for i, s := range secs {
		texto := strings.Join(s.linhas, "\n")
		if s.nome != "" {
			texto = "[" + s.nome + "]\n" + texto
		}
		chunks = append(chunks, ElevenChunk{Text: texto, DurationMs: durs[i], PositiveStyles: pos, NegativeStyles: []string{"instrumental", "spoken word"}})
	}
	return chunks, nil
}

// ElevenMusic gera a faixa. Com letra: plano em chunks (a voz canta a letra dada). Sem letra: só a
// descrição (estilos) — instrumental=true garante sem voz. segundos > 0 é a duração pedida.
func (c *Client) ElevenMusic(ctx context.Context, prompt, lyrics string, instrumental bool, segundos int) (*ElevenFaixa, error) {
	if c.elevenKey == "" {
		return nil, fmt.Errorf("music: sem chave")
	}
	prompt = strings.TrimSpace(prompt)
	if prompt == "" {
		return nil, fmt.Errorf("music: descrição vazia")
	}
	corpo := map[string]any{"model_id": ElevenPadrao, "with_timestamps": true}
	if l := strings.TrimSpace(lyrics); !instrumental && l != "" {
		if len([]rune(l)) > elevenLetraMax {
			return nil, fmt.Errorf("music: letra acima de %d caracteres", elevenLetraMax)
		}
		chunks, err := ElevenPlano(prompt, l, segundos)
		if err != nil {
			return nil, err
		}
		corpo["composition_plan"] = map[string]any{"chunks": chunks}
	} else {
		corpo["prompt"] = corta(prompt, elevenPromptMax)
		if instrumental {
			corpo["force_instrumental"] = true
		}
		if segundos >= 3 {
			corpo["music_length_ms"] = min(segundos, 600) * 1000
		}
	}
	raw, _ := json.Marshal(corpo)
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.elevenBase+"/v1/music/detailed?output_format="+url.QueryEscape("mp3_44100_128"), strings.NewReader(string(raw)))
	if err != nil {
		return nil, err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("xi-api-key", c.elevenKey)
	cli := &http.Client{Timeout: 280 * time.Second}
	res, err := cli.Do(req)
	if err != nil {
		return nil, fmt.Errorf("music: serviço indisponível")
	}
	defer res.Body.Close()
	if res.StatusCode != http.StatusOK {
		_, _ = io.Copy(io.Discard, io.LimitReader(res.Body, 1<<20))
		if res.StatusCode == http.StatusTooManyRequests {
			return nil, fmt.Errorf("music: serviço de música ocupado, tente de novo em instantes")
		}
		return nil, fmt.Errorf("music: geração recusada (HTTP %d)", res.StatusCode)
	}
	return lerMultipartEleven(res.Header.Get("Content-Type"), io.LimitReader(res.Body, 96<<20))
}

// lerMultipartEleven — separa o JSON (words_timestamps) e o áudio da resposta multipart.
func lerMultipartEleven(contentType string, corpo io.Reader) (*ElevenFaixa, error) {
	tipo, params, err := mime.ParseMediaType(contentType)
	if err != nil || !strings.HasPrefix(tipo, "multipart/") || params["boundary"] == "" {
		return nil, fmt.Errorf("music: resposta ilegível")
	}
	mr := multipart.NewReader(corpo, params["boundary"])
	var f ElevenFaixa
	for {
		p, err := mr.NextPart()
		if err == io.EOF {
			break
		}
		if err != nil {
			return nil, fmt.Errorf("music: resposta ilegível")
		}
		dados, err := io.ReadAll(p)
		if err != nil {
			return nil, fmt.Errorf("music: resposta ilegível")
		}
		pt, _, _ := mime.ParseMediaType(p.Header.Get("Content-Type"))
		switch {
		case pt == "application/json":
			var j struct {
				Words []struct {
					Word    string  `json:"word"`
					StartMs float64 `json:"start_ms"`
					EndMs   float64 `json:"end_ms"`
				} `json:"words_timestamps"`
			}
			if json.Unmarshal(dados, &j) == nil {
				for _, w := range j.Words {
					if strings.TrimFunc(w.Word, unicode.IsSpace) == "" {
						continue
					}
					f.Palavras = append(f.Palavras, Palavra{Word: w.Word, Start: w.StartMs / 1000, End: w.EndMs / 1000})
				}
			}
		case strings.HasPrefix(pt, "audio/") || pt == "application/octet-stream":
			f.Audio = dados
		}
	}
	if len(f.Audio) == 0 {
		return nil, fmt.Errorf("music: a geração não devolveu áudio")
	}
	return &f, nil
}
