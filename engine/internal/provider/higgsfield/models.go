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
	// Res — valores aceitos pelo campo de resolução/modo do schema (ResField, padrão "resolution").
	// A variante escolhida vem no id do catálogo ("base@720p"); fora da lista não é enviada.
	Res      []string
	ResField string
}

// Family — um modelo do catálogo: `provider_model_id` do console = Base.
// Text = workflow só com texto; Image = workflow com imagem(ns) de referência (i2v / edit).
type Family struct {
	Base  string
	Kind  Kind
	Text  *Endpoint
	Image *Endpoint
	Ref   *RefEndpoint // reference-to-video (vídeos + imagens de referência); nil = não tem
	// variant — sufixo "@..." do id do catálogo (resolução ou modo). Preenchido pelo Lookup.
	variant string
}

func campoRes(f string) string {
	if f == "" {
		return "resolution"
	}
	return f
}

// valorRes devolve o valor exato do enum (caixa do schema: "2K", "TURBO") ou "".
func valorRes(xs []string, v string) string {
	for _, x := range xs {
		if strings.EqualFold(x, v) {
			return x
		}
	}
	return ""
}

// RefEndpoint — workflow reference-to-video: listas ordenadas de imagens e vídeos de referência
// (o prompt cita "image N" / "video N" nessa ordem). Schema fechado como os outros.
type RefEndpoint struct {
	Suffix      string
	Aspects     []string
	DurMin      int
	DurMax      int
	Resolutions []string
	ResField    string // padrão "resolution" (Kling O3/Omni usam "mode": std|pro)
	ImageMax    int
	VideoMax    int
	Extra       map[string]any
}

var (
	aspectsSeedance = []string{"16:9", "4:3", "1:1", "3:4", "9:16", "21:9"}
	aspectsKling    = []string{"16:9", "9:16", "1:1"}
	aspectsAlibaba  = []string{"16:9", "9:16", "1:1", "4:3", "3:4"}
	aspectsH3       = []string{"21:9", "16:9", "4:3", "1:1", "3:4", "9:16"}
	aspectsLTX      = []string{"16:9", "9:16"}
	aspectsGrokV    = []string{"1:1", "16:9", "9:16", "4:3", "3:4", "3:2", "2:3"}
	aspectsSoul     = []string{"9:16", "16:9", "4:3", "3:4", "1:1", "2:3", "3:2"}
	aspectsQwen     = []string{"1:1", "2:3", "3:2", "3:4", "4:3", "7:9", "9:7", "9:16", "16:9", "21:9"}
	aspectsGrokI    = []string{"1:1", "1:2", "2:1", "3:2", "2:3", "4:3", "3:4", "16:9", "9:16"}
	aspectsRecraft  = []string{"1:1", "2:1", "1:2", "3:2", "2:3", "4:3", "3:4", "5:4", "4:5", "16:9", "9:16"}
	aspectsIdeogram = []string{"1:1", "1:2", "2:1", "2:3", "3:2", "4:5", "5:4", "9:16", "16:9", "3:4", "4:3"}

	res3   = []string{"480p", "720p", "1080p"}
	res2   = []string{"720p", "1080p"}
	semSom = map[string]any{"sound": "off"} // Kling: o filme ganha voz e trilha depois; som nativo dobra o preço
)

// kling3 — Kling 3.0 std|pro|4k (docs/models/kling-3/*.md): 3–15 s, i2v sem aspecto, som desligado.
func kling3(base string) Family {
	return Family{Base: base, Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsKling, DurMin: 3, DurMax: 15, Extra: semSom},
		Image: &Endpoint{Suffix: "/image-to-video", DurMin: 3, DurMax: 15, ImageField: "image_url", ImageMax: 1, Extra: semSom},
	}
}

// wan3 — Wan 3.0 e 3.0 Prime (docs/models/wan-3*.md): 2–30 s; referência com até 10 imagens e
// 5 vídeos. Com vídeo de entrada: 480p US$0,0747/s (Prime 0,1013) — a referência mais barata.
func wan3(base string) Family {
	return Family{Base: base, Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsSeedance[:5], DurMin: 2, DurMax: 30, Res: res3},
		Image: &Endpoint{Suffix: "/image-to-video", Aspects: aspectsSeedance[:5], DurMin: 2, DurMax: 30, ImageField: "image_url", ImageMax: 1, Res: res3},
		Ref: &RefEndpoint{Suffix: "/reference-to-video", Aspects: aspectsSeedance[:5], DurMin: 2, DurMax: 30,
			Resolutions: res3, ImageMax: 10, VideoMax: 5},
	}
}

// happyHorse — HappyHorse 1.0/1.1 (docs/models/happy-horse-1*.md): t2v 3–15 s, i2v 2–15 s.
func happyHorse(base string) Family {
	return Family{Base: base, Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsAlibaba, DurMin: 3, DurMax: 15, Res: res2},
		Image: &Endpoint{Suffix: "/image-to-video", DurMin: 2, DurMax: 15, ImageField: "image_url", ImageMax: 1, Res: res2},
	}
}

// ltx — LTX-2.5 fast|pro (docs/models/ltx-2-5/*.md): 6|8|10 s (campo obrigatório), 16:9|9:16.
func ltx(base string, res []string) Family {
	d := map[string]any{"duration": 6}
	return Family{Base: base, Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsLTX, DurEnum: []int{6, 8, 10}, Res: res, Extra: d},
		Image: &Endpoint{Suffix: "/image-to-video", Aspects: aspectsLTX, DurEnum: []int{6, 8, 10}, ImageField: "image_url", ImageMax: 1, Res: res, Extra: d},
	}
}

// klingRef — Kling O3 e Omni (docs/models/kling-o3, kling-omni): o modo (std 720p | pro 1080p)
// faz o papel da resolução; video-reference aceita 1 vídeo + até 4 imagens, 3–10 s.
func klingRef(base string, imgDurEnum []int, txtMax int, modos []string) Family {
	img := &Endpoint{Suffix: "/first-last-frame", Aspects: aspectsKling, ImageField: "first_frame_url", ImageMax: 1, Res: modos, ResField: "mode"}
	if len(imgDurEnum) > 0 {
		img.DurEnum = imgDurEnum
	} else {
		img.DurMin, img.DurMax = 3, 15
	}
	return Family{Base: base, Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/image-reference", Aspects: aspectsKling, DurMin: 3, DurMax: txtMax, Res: modos, ResField: "mode"},
		Image: img,
		Ref: &RefEndpoint{Suffix: "/video-reference", Aspects: aspectsKling, DurMin: 3, DurMax: 10,
			Resolutions: []string{"std", "pro"}, ResField: "mode", ImageMax: 4, VideoMax: 1},
	}
}

func recraft(base string) Family {
	return Family{Base: base, Kind: KindImage, Text: &Endpoint{Suffix: "/text-to-image", Aspects: aspectsRecraft}}
}

// families — SÓ o que foi lido na doc oficial (esquemas conferidos workflow a workflow em
// 2026-12-07 e de novo em 2026-12-11, com o preço do POST /estimate). Modelo novo = ler o schema
// na doc e acrescentar aqui, com teste. Ficam de fora de propósito: edição/extensão de vídeo,
// troca de movimento (Genjutsu, Motion Control), Cinema Studio (cobra por token) e os estúdios de
// marketing (cobram por token e têm presets próprios).
var families = map[string]Family{
	// ── Imagem ──
	// SOUL V2 (docs/models/soul-2): só texto, US$0,004 (720p) a 0,006 (1080p) por imagem.
	"higgsfield-ai/soul/v2/standard": {
		Base: "higgsfield-ai/soul/v2/standard", Kind: KindImage,
		Text: &Endpoint{Aspects: aspectsSoul, Res: res2},
	},
	// Soul Cinema (docs/models/soul-cinema): só texto, mesmo preço do Soul V2, tom de cinema.
	"higgsfield-ai/soul/cinema": {
		Base: "higgsfield-ai/soul/cinema", Kind: KindImage,
		Text: &Endpoint{Aspects: aspectsSoul, Res: res2},
	},
	// Qwen Image 3: t2i + edit com 1..3 referências; US$0,04 (1k) / 0,075 (2k).
	"alibaba/qwen-image-3": {
		Base: "alibaba/qwen-image-3", Kind: KindImage,
		Text:  &Endpoint{Suffix: "/text-to-image", Aspects: aspectsQwen, Res: []string{"1k", "2k"}},
		Image: &Endpoint{Suffix: "/edit", ImageField: "image_urls", ImageMax: 3, Aspects: aspectsQwen, Res: []string{"1k", "2k"}},
	},
	// Grok Imagine Image 2.0: gera e edita (até 10 referências) no mesmo endpoint; US$0,07–0,08.
	"xai/grok-imagine-image-2.0": {
		Base: "xai/grok-imagine-image-2.0", Kind: KindImage,
		Text:  &Endpoint{Aspects: aspectsGrokI, Res: []string{"1k", "2k"}},
		Image: &Endpoint{Aspects: aspectsGrokI, ImageField: "image_urls", ImageMax: 10, Res: []string{"1k", "2k"}},
	},
	// Recraft V4.1 (vetorial/design): normal US$0,035, Pro US$0,21; Utility = variante de ícones/UI.
	"recraft/v4.1":             recraft("recraft/v4.1"),
	"recraft/v4.1/pro":         recraft("recraft/v4.1/pro"),
	"recraft/v4.1/utility":     recraft("recraft/v4.1/utility"),
	"recraft/v4.1/utility/pro": recraft("recraft/v4.1/utility/pro"),
	// Ideogram V4 (texto dentro da imagem): 1 imagem de referência; a variante é a velocidade.
	"ideogram/v4.0": {
		Base: "ideogram/v4.0", Kind: KindImage,
		Text:  &Endpoint{Aspects: aspectsIdeogram, Res: []string{"TURBO", "DEFAULT", "QUALITY"}, ResField: "rendering_speed"},
		Image: &Endpoint{Aspects: aspectsIdeogram, ImageField: "image_url", ImageMax: 1, Res: []string{"TURBO", "DEFAULT", "QUALITY"}, ResField: "rendering_speed"},
	},
	// Z-Image Turbo: o mais barato, US$0,015 por imagem.
	"z-image/turbo": {
		Base: "z-image/turbo", Kind: KindImage,
		Text: &Endpoint{Aspects: aspectsQwen, Res: []string{"1k", "2k"}},
	},

	// ── Vídeo ──
	// Seedance 2.5: 4–30 s; i2v sem aspecto. 480p US$0,1177/s (com vídeo de entrada 0,1387).
	"bytedance/seedance-2.5": {
		Base: "bytedance/seedance-2.5", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsSeedance, DurMin: 4, DurMax: 30, Res: res3},
		Image: &Endpoint{Suffix: "/image-to-video", DurMin: 4, DurMax: 30, ImageField: "image_url", ImageMax: 1, Res: res3},
		Ref: &RefEndpoint{Suffix: "/reference-to-video", Aspects: aspectsSeedance, DurMin: 4, DurMax: 30,
			Resolutions: res3, ImageMax: 30, VideoMax: 10},
	},
	// Seedance 2.0: 4–15 s. 480p US$0,0804/s (com vídeo de entrada 0,0991).
	"bytedance/seedance-2.0": {
		Base: "bytedance/seedance-2.0", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsSeedance, DurMin: 4, DurMax: 15, Res: res3},
		Image: &Endpoint{Suffix: "/image-to-video", DurMin: 4, DurMax: 15, ImageField: "image_url", ImageMax: 1, Res: res3},
		Ref: &RefEndpoint{Suffix: "/reference-to-video", Aspects: aspectsSeedance, DurMin: 4, DurMax: 15,
			Resolutions: res3, ImageMax: 9, VideoMax: 3},
	},
	// Kling 3.0: std 720p US$0,0714/s · pro 1080p 0,0962 · 4K 0,3151 (sem som).
	"kling-video/v3.0/std": kling3("kling-video/v3.0/std"),
	"kling-video/v3.0/pro": kling3("kling-video/v3.0/pro"),
	"kling-video/v3.0/4k":  kling3("kling-video/v3.0/4k"),
	// Kling 3.0 Turbo: 720p US$0,0839/s, 1080p 0,1049; i2v exige prompt; sem campo de som.
	"kling-video/v3.0-turbo": {
		Base: "kling-video/v3.0-turbo", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsKling, DurMin: 3, DurMax: 15, Res: res2},
		Image: &Endpoint{Suffix: "/image-to-video", DurMin: 3, DurMax: 15, ImageField: "image_url", ImageMax: 1, Res: res2},
	},
	// Kling 2.6 Pro: 5|10 s, 1080p US$0,0666/s sem som.
	"kling-video/v2.6/pro": {
		Base: "kling-video/v2.6/pro", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsKling, DurEnum: []int{5, 10}, Extra: semSom},
		Image: &Endpoint{Suffix: "/image-to-video", DurEnum: []int{5, 10}, ImageField: "image_url", ImageMax: 1, Extra: semSom},
	},
	// Kling 2.5 Turbo: Pro 1080p US$0,0525/s; Standard (só i2v) 720p US$0,0315/s — o i2v mais barato.
	"kling-video/v2.5-turbo/pro": {
		Base: "kling-video/v2.5-turbo/pro", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", DurEnum: []int{5, 10}},
		Image: &Endpoint{Suffix: "/image-to-video", DurEnum: []int{5, 10}, ImageField: "image_url", ImageMax: 1},
	},
	"kling-video/v2.5-turbo/standard": {
		Base: "kling-video/v2.5-turbo/standard", Kind: KindVideo,
		Image: &Endpoint{Suffix: "/image-to-video", DurEnum: []int{5, 10}, ImageField: "image_url", ImageMax: 1},
	},
	// Kling O3 e Omni: referência de vídeo 720p US$0,0945/s (O3 1080p 0,1263; Omni 0,1252).
	"kling-video/o3":   klingRef("kling-video/o3", nil, 15, []string{"std", "pro", "4k"}),
	"kling-video/omni": klingRef("kling-video/omni", []int{5, 10}, 10, []string{"std", "pro"}),
	// Wan 3.0 / 3.0 Prime: t2v/i2v 480p US$0,0375/s (Prime 0,051).
	"alibaba/wan-3.0":       wan3("alibaba/wan-3.0"),
	"alibaba/wan-3.0-prime": wan3("alibaba/wan-3.0-prime"),
	// HappyHorse: 5 s 720p US$0,70 (1.0 e 1.1); 1080p 1,40 (1.0) / 0,90 (1.1).
	"alibaba/happy-horse":      happyHorse("alibaba/happy-horse"),
	"alibaba/happy-horse/v1.1": happyHorse("alibaba/happy-horse/v1.1"),
	// HappyWan (Alibaba): 2–45 s numa geração, com áudio nativo. A doc oficial ainda não tem a
	// página (2026-12-11); campos e enums lidos das mensagens de validação da própria API (pedido
	// recusado não é cobrado) e conferidos em 2 gerações reais. 480p US$0,05/s · 720p 0,10 ·
	// 1080p 0,20. O reference-to-video exige áudio de entrada: fica de fora até sair a doc.
	"alibaba/happy-wan": {
		Base: "alibaba/happy-wan", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsH3, DurMin: 2, DurMax: 45, Res: res3},
		Image: &Endpoint{Suffix: "/image-to-video", DurMin: 2, DurMax: 45, ImageField: "image_url", ImageMax: 1, Res: res3},
	},
	// Wan 2.7: 2–15 s, 720p US$0,075/s; referência até 5 itens (imagens + vídeos), 16:9|9:16.
	"wan/v2.7": {
		Base: "wan/v2.7", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsAlibaba, DurMin: 2, DurMax: 15, Res: res2},
		Image: &Endpoint{Suffix: "/image-to-video", DurMin: 2, DurMax: 15, ImageField: "image_url", ImageMax: 1, Res: res2},
		Ref: &RefEndpoint{Suffix: "/reference-to-video", Aspects: aspectsLTX, DurMin: 2, DurMax: 10,
			Resolutions: res2, ImageMax: 4, VideoMax: 1},
	},
	// Wan 2.6: 5|10|15 s, sem aspecto no t2v; 720p US$0,0752/s.
	"wan/v2.6": {
		Base: "wan/v2.6", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", DurEnum: []int{5, 10, 15}, Res: res2},
		Image: &Endpoint{Suffix: "/image-to-video", DurEnum: []int{5, 10, 15}, ImageField: "image_url", ImageMax: 1, Res: res3},
	},
	// MAGI-2 (Sand AI; doc em dash.higgsfield.ai/models/sand/magi-2/*/llms.txt, lida em
	// 2026-12-12): 1080p fixo, 4–30 s, 6 aspectos, som nativo (generate_audio, padrão ligado).
	// i2v aceita quadro final (end_image_url, ainda não usado aqui); referência com até 10
	// imagens, 5 vídeos e 5 áudios. Console: "a partir de US$0,080/s". Em 2026-12-12 a nossa
	// chave recebeu 403 model_unavailable no /estimate — catálogo cadastrado DESLIGADO até abrir.
	"sand/magi-2": {
		Base: "sand/magi-2", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsH3, DurMin: 4, DurMax: 30, Res: []string{"1080p"}},
		Image: &Endpoint{Suffix: "/image-to-video", Aspects: aspectsH3, DurMin: 4, DurMax: 30, ImageField: "image_url", ImageMax: 1, Res: []string{"1080p"}},
		Ref: &RefEndpoint{Suffix: "/reference-to-video", Aspects: aspectsH3, DurMin: 4, DurMax: 30,
			Resolutions: []string{"1080p"}, ImageMax: 10, VideoMax: 5},
	},
	// MiniMax H3: 2K fixo, 5–15 s, US$0,13/s; referência com até 9 imagens e 3 vídeos.
	"minimax/h3": {
		Base: "minimax/h3", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", Aspects: aspectsH3, DurMin: 5, DurMax: 15},
		Image: &Endpoint{Suffix: "/image-to-video", Aspects: aspectsH3, DurMin: 5, DurMax: 15, ImageField: "image_url", ImageMax: 1},
		Ref:   &RefEndpoint{Suffix: "/reference-to-video", Aspects: aspectsH3, DurMin: 5, DurMax: 15, ImageMax: 9, VideoMax: 3},
	},
	// Hailuo 2.3 Standard: 6 ou 10 s, 768P fixo, US$0,28 / 0,56.
	"minimax/hailuo-2.3/standard": {
		Base: "minimax/hailuo-2.3/standard", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/text-to-video", DurEnum: []int{6, 10}},
		Image: &Endpoint{Suffix: "/image-to-video", DurEnum: []int{6, 10}, ImageField: "image_url", ImageMax: 1},
	},
	// PixVerse V6: 1–15 s; sem som 360p US$0,025/s · 540p 0,035 · 720p 0,045 · 1080p 0,09.
	"pixverse/v6": {
		Base: "pixverse/v6", Kind: KindVideo,
		Text: &Endpoint{Suffix: "/text-to-video", Aspects: aspectsSeedance[:5], DurMin: 1, DurMax: 15,
			Res: []string{"360p", "540p", "720p", "1080p"}, Extra: map[string]any{"generate_audio": false}},
		Image: &Endpoint{Suffix: "/image-to-video", DurMin: 1, DurMax: 15, ImageField: "image_url", ImageMax: 1,
			Res: []string{"360p", "540p", "720p", "1080p"}, Extra: map[string]any{"generate_audio": false}},
	},
	// LTX-2.5: Fast 720p–4K, Pro 720p/1080p.
	"lightricks/ltx-2.5/fast": ltxFast(),
	"lightricks/ltx-2.5/pro":  ltxPro(),
	// Grok Imagine Video 1.5: um endpoint só (texto ou 1º quadro); 5 s 480p US$0,40, 720p 0,70.
	"xai/grok-imagine-video/v1.5": {
		Base: "xai/grok-imagine-video/v1.5", Kind: KindVideo,
		Text:  &Endpoint{Suffix: "/reference-to-video", Aspects: aspectsGrokV, DurMin: 1, DurMax: 15, Res: res3},
		Image: &Endpoint{Suffix: "/reference-to-video", Aspects: aspectsGrokV, DurMin: 1, DurMax: 15, ImageField: "image_url", ImageMax: 1, Res: res3},
	},
}

// O LTX tem o sufixo de velocidade DEPOIS do workflow (/text-to-video/fast), então a base é a
// raiz e cada endpoint carrega o caminho inteiro.
func ltxFast() Family {
	f := ltx("lightricks/ltx-2.5", []string{"720p", "1080p", "2k", "4k"})
	f.Text.Suffix, f.Image.Suffix = "/text-to-video/fast", "/image-to-video/fast"
	return f
}

func ltxPro() Family {
	f := ltx("lightricks/ltx-2.5", res2)
	f.Text.Suffix, f.Image.Suffix = "/text-to-video/pro", "/image-to-video/pro"
	return f
}

// Lookup devolve a família pelo model do catálogo (tolera barra inicial/final e caixa).
func Lookup(model string) (Family, bool) {
	id := strings.Trim(strings.ToLower(strings.TrimSpace(model)), "/")
	variante := ""
	if i := strings.LastIndex(id, "@"); i > 0 {
		id, variante = id[:i], id[i+1:]
	}
	f, ok := families[id]
	f.variant = variante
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
	if v := valorRes(ep.Res, f.variant); v != "" {
		body[campoRes(ep.ResField)] = v
	}

	return f.Base + ep.Suffix, body, nil
}

// BuildRef — corpo do reference-to-video. Precisa de ao menos 1 vídeo ou 1 imagem de referência;
// as listas são cortadas no teto do schema (nunca mandadas acima: 422) e mantêm a ordem.
func (f Family) BuildRef(prompt, aspect, duration, resolution string, images, videos []string) (string, map[string]any, error) {
	ep := f.Ref
	if ep == nil {
		return "", nil, gerr.Configf("geração: este modelo não aceita vídeo de referência")
	}
	if strings.TrimSpace(prompt) == "" {
		return "", nil, gerr.Configf("geração: prompt vazio")
	}
	limpa := func(xs []string, max int) []string {
		out := make([]string, 0, len(xs))
		for _, x := range xs {
			if s := strings.TrimSpace(x); s != "" && len(out) < max {
				out = append(out, s)
			}
		}
		return out
	}
	imgs, vids := limpa(images, ep.ImageMax), limpa(videos, ep.VideoMax)
	if len(imgs) == 0 && len(vids) == 0 {
		return "", nil, gerr.Configf("geração: falta a referência")
	}
	body := map[string]any{"prompt": strings.TrimSpace(prompt)}
	if len(imgs) > 0 {
		body["image_urls"] = imgs
	}
	if len(vids) > 0 {
		body["video_urls"] = vids
	}
	if strings.TrimSpace(aspect) != "" {
		body["aspect_ratio"] = nearestAspect(aspect, ep.Aspects)
	}
	if d, ok := parseDuration(duration); ok {
		body["duration"] = min(max(d, ep.DurMin), ep.DurMax)
	}
	for k, v := range ep.Extra {
		body[k] = v
	}
	// Resolução: a pedida na chamada vence; sem ela, a variante do id ("base@480p").
	if v := valorRes(ep.Resolutions, resolution); v != "" {
		body[campoRes(ep.ResField)] = v
	} else if v := valorRes(ep.Resolutions, f.variant); v != "" {
		body[campoRes(ep.ResField)] = v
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
