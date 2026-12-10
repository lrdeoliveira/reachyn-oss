package higgsfield

import (
	"math"
	"strconv"
	"strings"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

// Kind — o que a família gera.
type Kind string

const (
	KindImage Kind = "image"
	KindVideo Kind = "video"
)

// Endpoint — um workflow (um path) com o que o schema dele declara. Campo vazio = o schema NÃO
// tem esse parâmetro e portanto não pode ser enviado (additionalProperties:false → 422).
type Endpoint struct {
	Suffix     string   // anexado à base da família ("" = a própria base)
	Aspects    []string // enum de aspect_ratio; vazio = sem campo (o i2v segue a imagem)
	DurMin     int      // duração em segundos (faixa); 0 = sem campo duration
	DurMax     int
	DurEnum    []int  // alternativa à faixa: valores permitidos (ex.: 6|10)
	ImageField string // "image_url" (1 imagem) | "image_urls" (lista); vazio = sem imagem de entrada
	ImageMax   int    // máx. de imagens aceitas pelo endpoint
	Extra      map[string]any
}

// Family — um modelo do catálogo: `provider_model_id` do console = Base.
// Text = workflow só com texto; Image = workflow com imagem(ns) de referência (i2v / edit).
type Family struct {
	Base  string
	Kind  Kind
	Text  *Endpoint
	Image *Endpoint
}

var aspectsSeedance = []string{"16:9", "4:3", "1:1", "3:4", "9:16", "21:9"}

// families — SÓ o que foi lido na doc oficial em 2026-12-07 (cada schema conferido na página do
// workflow). Modelo novo = ler o schema na doc e acrescentar aqui, com teste.
var families = map[string]Family{
	// Imagem — SOUL V2 (https://docs.higgsfield.ai/docs/models/soul-2/generate.md). Só texto.
	"higgsfield-ai/soul/v2/standard": {
		Base: "higgsfield-ai/soul/v2/standard", Kind: KindImage,
		Text: &Endpoint{Aspects: []string{"9:16", "16:9", "4:3", "3:4", "1:1", "2:3", "3:2"}},
	},
	// Imagem — Qwen Image 3: t2i + edit com 1..3 referências (docs/models/qwen-image-3/*.md).
	"alibaba/qwen-image-3": {
		Base: "alibaba/qwen-image-3", Kind: KindImage,
		Text: &Endpoint{Suffix: "/text-to-image", Aspects: []string{"1:1", "2:3", "3:2", "3:4", "4:3", "7:9", "9:7", "9:16", "16:9", "21:9"}},
		Image: &Endpoint{Suffix: "/edit", ImageField: "image_urls", ImageMax: 3,
			Aspects: []string{"1:1", "2:3", "3:2", "3:4", "4:3", "7:9", "9:7", "9:16", "16:9", "21:9"}},
	},
	// Vídeo — Seedance 2.5 (docs/models/seedance-2-5/*.md): 4–30 s; i2v não tem aspect_ratio.
	"bytedance/seedance-2.5": {
		Base: "bytedance/seedance-2.5", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsSeedance, DurMin: 4, DurMax: 30},
		Image: &Endpoint{Suffix: "/image-to-video", DurMin: 4, DurMax: 30, ImageField: "image_url", ImageMax: 1},
	},
	// Vídeo — Kling 3.0 Pro (docs/models/kling-3/pro-*.md): 3–15 s; i2v não tem aspect_ratio.
	"kling-video/v3.0/pro": {
		Base: "kling-video/v3.0/pro", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: []string{"16:9", "9:16", "1:1"}, DurMin: 3, DurMax: 15},
		Image: &Endpoint{Suffix: "/image-to-video", DurMin: 3, DurMax: 15, ImageField: "image_url", ImageMax: 1},
	},
	// Vídeo — Hailuo 2.3 Standard (docs/models/hailuo-2-3/*.md): 6 ou 10 s, 768P fixo.
	"minimax/hailuo-2.3/standard": {
		Base: "minimax/hailuo-2.3/standard", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", DurEnum: []int{6, 10}},
		Image: &Endpoint{Suffix: "/image-to-video", DurEnum: []int{6, 10}, ImageField: "image_url", ImageMax: 1},
	},
}

// Lookup devolve a família pelo model do catálogo (tolera barra inicial/final e caixa).
func Lookup(model string) (Family, bool) {
	f, ok := families[strings.Trim(strings.ToLower(strings.TrimSpace(model)), "/")]
	return f, ok
}

// Models — bases conhecidas (para testes/diagnóstico).
func Models() []string {
	out := make([]string, 0, len(families))
	for k := range families {
		out = append(out, k)
	}

	return out
}

// Build monta (path, corpo) de um pedido. refs não-vazio escolhe o workflow com imagem; modelo
// sem esse workflow é erro de CONTRATO (gerr.Config) — nunca ignora a referência em silêncio,
// porque o cliente pagaria por algo que não é o que pediu. duration/aspect em formato interno
// ("5", "9:16"); o que o enum do modelo não aceita é aproximado pelo valor mais próximo.
func (f Family) Build(prompt, aspect, duration string, refs []string) (string, map[string]any, error) {
	if strings.TrimSpace(prompt) == "" && f.Kind == KindVideo && len(refs) == 0 {
		return "", nil, gerr.Configf("geração: prompt vazio")
	}
	clean := make([]string, 0, len(refs))
	for _, r := range refs {
		if s := strings.TrimSpace(r); s != "" {
			clean = append(clean, s)
		}
	}
	ep := f.Text
	if len(clean) > 0 {
		ep = f.Image
		if ep == nil {
			return "", nil, gerr.Configf("geração: este modelo não aceita imagem de referência")
		}
	}
	if ep == nil {
		return "", nil, gerr.Configf("geração: este modelo não tem esse modo")
	}
	body := map[string]any{}
	if p := strings.TrimSpace(prompt); p != "" {
		body["prompt"] = p
	}
	for k, v := range ep.Extra {
		body[k] = v
	}
	if len(ep.Aspects) > 0 && strings.TrimSpace(aspect) != "" {
		body["aspect_ratio"] = nearestAspect(aspect, ep.Aspects)
	}
	if d, ok := parseDuration(duration); ok {
		switch {
		case len(ep.DurEnum) > 0:
			body["duration"] = nearestInt(d, ep.DurEnum)
		case ep.DurMax > 0:
			body["duration"] = min(max(d, ep.DurMin), ep.DurMax)
		}
	}
	if len(clean) > 0 {
		if len(clean) > ep.ImageMax {
			clean = clean[:ep.ImageMax]
		}
		if ep.ImageField == "image_urls" {
			body[ep.ImageField] = clean
		} else {
			body[ep.ImageField] = clean[0]
		}
	}

	return f.Base + ep.Suffix, body, nil
}

func parseDuration(s string) (int, bool) {
	s = strings.TrimSuffix(strings.TrimSpace(strings.ToLower(s)), "s")
	if s == "" {
		return 0, false
	}
	f, err := strconv.ParseFloat(s, 64)
	if err != nil || f <= 0 {
		return 0, false
	}

	return int(math.Round(f)), true
}

func nearestInt(v int, allowed []int) int {
	best := allowed[0]
	for _, a := range allowed {
		if abs(a-v) < abs(best-v) {
			best = a
		}
	}

	return best
}

func abs(i int) int {
	if i < 0 {
		return -i
	}

	return i
}

// nearestAspect — o aspecto do enum mais próximo (razão W/H em escala log); exato vence.
func nearestAspect(want string, allowed []string) string {
	want = strings.TrimSpace(want)
	for _, a := range allowed {
		if a == want {
			return a
		}
	}
	w := ratio(want)
	if w == 0 {
		w = 1
	}
	best, bestD := allowed[0], math.MaxFloat64
	for _, a := range allowed {
		r := ratio(a)
		if r == 0 {
			continue
		}
		if d := math.Abs(math.Log(r) - math.Log(w)); d < bestD {
			best, bestD = a, d
		}
	}

	return best
}

func ratio(a string) float64 {
	l, r, ok := strings.Cut(a, ":")
	if !ok {
		return 0
	}
	x, e1 := strconv.ParseFloat(l, 64)
	y, e2 := strconv.ParseFloat(r, 64)
	if e1 != nil || e2 != nil || y == 0 {
		return 0
	}

	return x / y
}
