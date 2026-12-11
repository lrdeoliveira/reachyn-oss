package content

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"regexp"
	"strings"
	"time"
)

// StylePalette guarda as cores hexadecimais extraídas de um estilo de canal
// (reusadas no tema de motion_card e nas legendas ASS word-level).
type StylePalette struct {
	Bg      string `json:"bg"`
	Primary string `json:"primary"`
	Accent  string `json:"accent"`
	Text    string `json:"text"`
}

// StyleSpec é a especificação executável de estilo de um canal ("alfaiate na vitrine":
// mede a estética visual e sonora sem copiar conteúdo, tema ou personagem da referência).
type StyleSpec struct {
	Nome              string       `json:"nome"`
	Paleta            StylePalette `json:"paleta"`
	IluminacaoTextura string       `json:"iluminacao_textura"`
	Tipografia        string       `json:"tipografia"`
	RitmoCorte        string       `json:"ritmo_corte"`
	Camera            string       `json:"camera"`
	Transicoes        string       `json:"transicoes"`
	Sfx               string       `json:"sfx"`
	DiretrizImagem    string       `json:"diretriz_imagem"`
	DiretrizVideo     string       `json:"diretriz_video"`
	AssinaturaVisual  string       `json:"assinatura_visual,omitempty"`
	NaoCopiar         []string     `json:"nao_copiar"`
}

var hexColorRe = regexp.MustCompile(`^#[0-9A-Fa-f]{6}$`)

const styleExtractPrompt = `Você é um diretor de arte analisando keyframes de 1 a 3 vídeos de referência para extrair uma ESPECIFICAÇÃO DE ESTILO reutilizável para um canal.

REGRA DE OURO ("alfaiate na vitrine"):
- Extraia SOMENTE o estilo visual, composição, paleta, luz/textura, tipografia, ritmo de corte, câmera, transições e assinatura sonora sugerida.
- NUNCA copie tema, assunto, roteiro, texto específico, marca, logotipo ou personagem da referência. Liste explicitamente em "nao_copiar" os elementos de conteúdo/identidade da referência que devem ficar de fora.

Responda APENAS com um JSON válido (sem markdown, sem comentários) seguindo exatamente este formato:
{
  "nome": "nome curto e descritivo do estilo em PT-BR",
  "paleta": {
    "bg": "#RRGGBB",
    "primary": "#RRGGBB",
    "accent": "#RRGGBB",
    "text": "#RRGGBB"
  },
  "iluminacao_textura": "descrição objetiva de luz, contraste, textura/traço",
  "tipografia": "estilo tipográfico, peso, caixa e hierarquia na tela",
  "ritmo_corte": "cadência de cortes e duração média de plano",
  "camera": "movimentos e enquadramentos típicos de câmera",
  "transicoes": "tipos de corte e transição entre cenas",
  "sfx": "assinatura sonora e efeitos recomendados",
  "diretriz_imagem": "diretriz direta em inglês (plain prose, até 3 frases) para prompts de geração de imagem",
  "diretriz_video": "diretriz direta em inglês (plain prose, até 3 frases) para prompts de movimento/vídeo",
  "assinatura_visual": "nenhuma | faixa_diagonal | barra_topo | moldura_editorial",
  "nao_copiar": ["personagens ou marcas da referência", "tema/assunto original"]
}`

const styleRefineSystem = `Você é um diretor de arte refinando UMA parte específica de uma especificação de estilo JSON (StyleSpec).
Regras:
- Altere SOMENTE o elemento solicitado pelo usuário, preservando integralmente todos os outros campos do JSON.
- Mantenha as cores da paleta em formato #RRGGBB válido.
- Preserve a trava "nao_copiar" (nunca copiar conteúdo/personagem/marca de terceiros).
- Responda APENAS com o JSON completo atualizado, sem markdown.`

// ExtractStyleFractions distribui ~8-12 posições uniformes (0.08..0.92) entre 1 a 3 vídeos.
func ExtractStyleFractions(videoCount int) []float64 {
	switch {
	case videoCount <= 1:
		return []float64{0.08, 0.19, 0.30, 0.42, 0.54, 0.66, 0.78, 0.90}
	case videoCount == 2:
		return []float64{0.10, 0.30, 0.52, 0.72, 0.90}
	default:
		return []float64{0.12, 0.40, 0.68, 0.90}
	}
}

// ExtractStyle extrai keyframes de 1-3 vídeos via ffmpeg-service (/frames-at) e gera um StyleSpec
// estruturado via modelo de visão. Retorna (spec, framesAnalisados, err).
func (s *Service) ExtractStyle(ctx context.Context, videoURLs []string, hint string) (StyleSpec, int, error) {
	var clean []string
	for _, u := range videoURLs {
		t := strings.TrimSpace(u)
		if t != "" {
			clean = append(clean, t)
		}
	}
	if len(clean) == 0 || len(clean) > 3 {
		return StyleSpec{}, 0, fmt.Errorf("extrator de estilo: informe de 1 a 3 vídeos de referência")
	}

	fracs := ExtractStyleFractions(len(clean))
	var frameURLs []string
	var rhythmNotes []string
	for _, vURL := range clean {
		useFracs := fracs
		if sc, err := s.media.SceneCuts(ctx, vURL, len(fracs)); err == nil && len(sc.Fractions) > 0 {
			useFracs = sc.Fractions
			rhythmNotes = append(rhythmNotes, fmt.Sprintf("%.1fs/plano (%.1f cortes/min, cadência %s)", sc.AvgShotSec, sc.CutsPerMin, sc.Cadence))
		}
		urls, err := s.media.FramesAt(ctx, vURL, useFracs)
		if err != nil {
			continue
		}
		for _, fu := range urls {
			if strings.TrimSpace(fu) != "" {
				frameURLs = append(frameURLs, strings.TrimSpace(fu))
			}
		}
	}
	if len(frameURLs) == 0 {
		return StyleSpec{}, 0, fmt.Errorf("extrator de estilo: não foi possível extrair quadros dos vídeos")
	}
	// Limita a 10 keyframes para manter a chamada de visão rápida e econômica.
	if len(frameURLs) > 10 {
		frameURLs = frameURLs[:10]
	}

	var imgs []string
	for _, fu := range frameURLs {
		data := buscarBytes(ctx, fu)
		if len(data) == 0 {
			continue
		}
		imgs = append(imgs, "data:"+sniffImageMime(data)+";base64,"+base64.StdEncoding.EncodeToString(data))
	}
	if len(imgs) == 0 {
		return StyleSpec{}, 0, fmt.Errorf("extrator de estilo: falha ao ler os quadros extraídos")
	}

	prompt := styleExtractPrompt
	if len(rhythmNotes) > 0 {
		prompt += "\nMétricas reais de cortes medidas por FFmpeg na referência: " + strings.Join(rhythmNotes, "; ")
	}
	if h := strings.TrimSpace(hint); h != "" {
		if len(h) > 400 {
			h = h[:400]
		}
		prompt += "\nFoco adicional pedido pelo criador: " + h
	}

	vctx, cancel := context.WithTimeout(ctx, 120*time.Second)
	defer cancel()
	raw, err := s.image.VisionDescribeMany(vctx, "", prompt, imgs)
	if err != nil {
		return StyleSpec{}, len(imgs), err
	}
	spec, err := ParseStyleSpecJSON(raw)
	if err != nil {
		return StyleSpec{}, len(imgs), err
	}
	return spec, len(imgs), nil
}

// RefineStyleSpec reescreve apenas o elemento pedido de um StyleSpec existente.
func (s *Service) RefineStyleSpec(ctx context.Context, current StyleSpec, element, instruction string) (StyleSpec, error) {
	el := strings.TrimSpace(element)
	inst := strings.TrimSpace(instruction)
	if el == "" || inst == "" {
		return StyleSpec{}, fmt.Errorf("refino de estilo: informe elemento e instrução")
	}
	norm := NormalizeStyleSpec(current)
	curJSON, err := json.Marshal(norm)
	if err != nil {
		return StyleSpec{}, err
	}
	userMsg := fmt.Sprintf("StyleSpec atual:\n%s\n\nElemento para refinar: %s\nAjuste desejado: %s", string(curJSON), el, inst)

	rctx, cancel := context.WithTimeout(ctx, 60*time.Second)
	defer cancel()
	raw, err := s.llm.M3(rctx, styleRefineSystem, userMsg, 1200)
	if err != nil {
		return StyleSpec{}, err
	}
	updated, err := ParseStyleSpecJSON(raw)
	if err != nil {
		return StyleSpec{}, err
	}
	return updated, nil
}

// ParseStyleSpecJSON limpa eventual bloco markdown e faz parse + normalização do StyleSpec.
func ParseStyleSpecJSON(raw string) (StyleSpec, error) {
	s := strings.TrimSpace(raw)
	if i := strings.Index(s, "{"); i >= 0 {
		if j := strings.LastIndex(s, "}"); j > i {
			s = s[i : j+1]
		}
	}
	var spec StyleSpec
	if err := json.Unmarshal([]byte(s), &spec); err != nil {
		return StyleSpec{}, fmt.Errorf("extrator de estilo: resposta inválida (%w)", err)
	}
	return NormalizeStyleSpec(spec), nil
}

// NormalizeStyleSpec garante defaults seguros e cores #RRGGBB válidas.
func NormalizeStyleSpec(spec StyleSpec) StyleSpec {
	spec.Nome = strings.TrimSpace(spec.Nome)
	if spec.Nome == "" {
		spec.Nome = "Estilo do Canal"
	}
	spec.Paleta.Bg = validHexOr(spec.Paleta.Bg, "#0B0F19")
	spec.Paleta.Primary = validHexOr(spec.Paleta.Primary, "#1E293B")
	spec.Paleta.Accent = validHexOr(spec.Paleta.Accent, "#F97316")
	spec.Paleta.Text = validHexOr(spec.Paleta.Text, "#F8FAFC")

	spec.IluminacaoTextura = strings.TrimSpace(spec.IluminacaoTextura)
	spec.Tipografia = strings.TrimSpace(spec.Tipografia)
	spec.RitmoCorte = strings.TrimSpace(spec.RitmoCorte)
	spec.Camera = strings.TrimSpace(spec.Camera)
	spec.Transicoes = strings.TrimSpace(spec.Transicoes)
	spec.Sfx = strings.TrimSpace(spec.Sfx)
	spec.DiretrizImagem = strings.TrimSpace(spec.DiretrizImagem)
	spec.DiretrizVideo = strings.TrimSpace(spec.DiretrizVideo)
	spec.AssinaturaVisual = validAssinaturaVisual(spec.AssinaturaVisual)

	var cleanNao []string
	for _, n := range spec.NaoCopiar {
		if t := strings.TrimSpace(n); t != "" {
			cleanNao = append(cleanNao, t)
		}
	}
	if len(cleanNao) == 0 {
		cleanNao = []string{"tema original da referência", "personagens e marcas de terceiros"}
	}
	spec.NaoCopiar = cleanNao
	return spec
}

// FormatStylePrompt converte um StyleSpec em bloco compacto para injetar nos prompts
// de imagem/vídeo (/v1/voximage, /v1/filmclip).
func FormatStylePrompt(spec StyleSpec) string {
	s := NormalizeStyleSpec(spec)
	var parts []string
	if s.DiretrizImagem != "" {
		parts = append(parts, "Visual style: "+s.DiretrizImagem)
	} else if s.IluminacaoTextura != "" {
		parts = append(parts, "Lighting & texture: "+s.IluminacaoTextura)
	}
	if s.DiretrizVideo != "" {
		parts = append(parts, "Motion & camera: "+s.DiretrizVideo)
	} else if s.Camera != "" {
		parts = append(parts, "Camera: "+s.Camera)
	}
	parts = append(parts, fmt.Sprintf("Palette: bg %s, primary %s, accent %s, text %s.",
		s.Paleta.Bg, s.Paleta.Primary, s.Paleta.Accent, s.Paleta.Text))
	return strings.Join(parts, " ")
}

func validHexOr(raw, fallback string) string {
	v := strings.TrimSpace(raw)
	if hexColorRe.MatchString(v) {
		return strings.ToUpper(v)
	}
	return fallback
}

func validAssinaturaVisual(raw string) string {
	switch strings.ToLower(strings.TrimSpace(raw)) {
	case "faixa_diagonal", "barra_topo", "moldura_editorial":
		return strings.ToLower(strings.TrimSpace(raw))
	default:
		return "nenhuma"
	}
}
