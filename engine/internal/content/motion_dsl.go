package content

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"regexp"
	"strconv"
	"strings"
	"time"
	"unicode"
)

// MotionCardSpec é o payload validado enviado ao sidecar reachyn-motion-renderer.
type MotionCardSpec struct {
	Template    string       `json:"template"`
	Title       string       `json:"title"`
	Subtitle    string       `json:"subtitle,omitempty"`
	Items       []string     `json:"items,omitempty"`
	Core        string       `json:"core,omitempty"`
	Theme       StylePalette `json:"theme"`
	Signature   string       `json:"signature,omitempty"`
	Aspect      string       `json:"aspect"`
	DurationSec float64      `json:"duration_sec"`
	FPS         int          `json:"fps"`
}

// ParseMotionDSL converte uma diretiva curta de beat (inspirada no mira-animator) em
// MotionCardSpec validado por schema fixo (nunca HTML arbitrário).
//
// Sintaxes suportadas:
//   - linha: A, B, C                 -> card_fluxo
//   - orbita: A, B, C @ NÚCLEO       -> card_orbital
//   - escada: Nível 1, Nível 2, ...  -> card_escada
//   - compara: Antes | Depois        -> card_comparacao
//   - metricas: +120% Alcance, 3x    -> card_metricas
//   - capa: Título | Subtítulo       -> card_capa
//
// Modelos 3D (Three.js no renderer, 2026-12-13):
//   - vidro: Título | Subtítulo      -> card_vidro_3d (cartão de vidro girando)
//   - globo: São Paulo > Lisboa, ... -> card_globo_3d (rotas; 1 a 4, ou cidades em sequência;
//     só cidades de cidades_globo.json, a mesma lista do renderer; as outras são recusadas pelo nome)
//   - grafico3d: Jan 12, Fev 30, ... -> card_grafico_3d (2 a 6 barras com número)
func ParseMotionDSL(directive, title, aspect string, durationSec float64, theme *StylePalette) (MotionCardSpec, error) {
	raw := strings.TrimSpace(directive)
	if raw == "" {
		return MotionCardSpec{}, fmt.Errorf("diretiva motion_dsl vazia")
	}
	colon := strings.Index(raw, ":")
	if colon <= 0 {
		return MotionCardSpec{}, fmt.Errorf("diretiva motion_dsl inválida (use 'tipo: itens')")
	}
	kind := strings.ToLower(strings.TrimSpace(raw[:colon]))
	body := strings.TrimSpace(raw[colon+1:])
	if body == "" {
		return MotionCardSpec{}, fmt.Errorf("diretiva %q sem conteúdo", kind)
	}

	pal := StylePalette{Bg: "#0B0F19", Primary: "#1E293B", Accent: "#F97316", Text: "#F8FAFC"}
	if theme != nil {
		pal = NormalizeStyleSpec(StyleSpec{Paleta: *theme}).Paleta
	}

	asp := strings.TrimSpace(aspect)
	if asp != "16:9" && asp != "9:16" && asp != "1:1" {
		asp = "9:16"
	}
	dur := durationSec
	if dur <= 0 {
		dur = 4.5
	}
	if dur < 1.5 {
		dur = 1.5
	}
	if dur > 20.0 {
		dur = 20.0
	}

	spec := MotionCardSpec{
		Title:       strings.TrimSpace(title),
		Theme:       pal,
		Aspect:      asp,
		DurationSec: dur,
		FPS:         30,
	}

	switch kind {
	case "linha", "fluxo":
		items := splitTrim(body, ",")
		if len(items) < 2 || len(items) > 6 {
			return MotionCardSpec{}, fmt.Errorf("linha/fluxo exige de 2 a 6 etapas")
		}
		spec.Template = "card_fluxo"
		spec.Items = items
	case "orbita", "orbital":
		parts := strings.SplitN(body, "@", 2)
		items := splitTrim(parts[0], ",")
		if len(items) < 2 || len(items) > 6 {
			return MotionCardSpec{}, fmt.Errorf("orbita exige de 2 a 6 satélites")
		}
		core := "NÚCLEO"
		if len(parts) == 2 && strings.TrimSpace(parts[1]) != "" {
			core = strings.TrimSpace(parts[1])
		}
		spec.Template = "card_orbital"
		spec.Items = items
		spec.Core = core
	case "escada":
		items := splitTrim(body, ",")
		if len(items) < 2 || len(items) > 5 {
			return MotionCardSpec{}, fmt.Errorf("escada exige de 2 a 5 degraus")
		}
		spec.Template = "card_escada"
		spec.Items = items
	case "compara", "comparacao":
		items := splitTrim(body, "|")
		if len(items) != 2 {
			return MotionCardSpec{}, fmt.Errorf("compara exige exatamente 2 lados separados por '|'")
		}
		spec.Template = "card_comparacao"
		spec.Items = items
	case "metricas", "metrica":
		items := splitTrim(body, ",")
		if len(items) < 1 || len(items) > 4 {
			return MotionCardSpec{}, fmt.Errorf("metricas exige de 1 a 4 indicadores")
		}
		spec.Template = "card_metricas"
		spec.Items = items
	case "capa":
		parts := splitTrim(body, "|")
		spec.Template = "card_capa"
		if len(parts) >= 1 && parts[0] != "" {
			spec.Title = parts[0]
		}
		if len(parts) >= 2 {
			spec.Subtitle = parts[1]
		}
	case "quadro", "whiteboard":
		parts := strings.SplitN(body, "|", 2)
		spec.Template = "card_whiteboard"
		if len(parts) == 2 {
			spec.Title = strings.TrimSpace(parts[0])
			spec.Items = splitTrim(parts[1], ",")
		} else {
			spec.Items = splitTrim(body, ",")
		}
		if len(spec.Items) < 1 || len(spec.Items) > 5 {
			return MotionCardSpec{}, fmt.Errorf("quadro/whiteboard exige de 1 a 5 pontos")
		}
	case "minimal", "linha-minimal":
		parts := splitTrim(body, "|")
		spec.Template = "card_minimal"
		if len(parts) >= 1 && parts[0] != "" {
			spec.Title = parts[0]
		}
		if len(parts) >= 2 {
			spec.Subtitle = parts[1]
		}
	case "vidro", "vidro3d":
		parts := splitTrim(body, "|")
		spec.Template = "card_vidro_3d"
		if len(parts) >= 1 {
			spec.Title = parts[0]
		}
		if len(parts) >= 2 {
			spec.Subtitle = parts[1]
		}
	case "globo", "globo3d", "rotas":
		items := splitTrim(body, ",")
		comSeta := strings.Contains(body, ">")
		if comSeta && (len(items) < 1 || len(items) > 4) {
			return MotionCardSpec{}, fmt.Errorf("globo exige de 1 a 4 rotas (Origem > Destino)")
		}
		if !comSeta && (len(items) < 2 || len(items) > 5) {
			return MotionCardSpec{}, fmt.Errorf("globo exige de 2 a 5 cidades, ou rotas com '>'")
		}
		for _, it := range items {
			if comSeta && len(splitTrim(it, ">")) != 2 {
				return MotionCardSpec{}, fmt.Errorf("rota do globo sem as duas pontas: %q", it)
			}
		}
		if err := conferirCidadesDoGlobo(items); err != nil {
			return MotionCardSpec{}, err
		}
		spec.Template = "card_globo_3d"
		spec.Items = items
	case "grafico3d", "grafico", "barras":
		items := barrasDoBody(body)
		if len(items) < 2 || len(items) > 6 {
			return MotionCardSpec{}, fmt.Errorf("gráfico 3D exige de 2 a 6 barras")
		}
		algumNaoZero := false
		for _, it := range items {
			if !strings.ContainsAny(it, "0123456789") {
				return MotionCardSpec{}, fmt.Errorf("barra do gráfico sem número: %q", it)
			}
			v, ok := numeroDaBarra(it)
			if !ok {
				return MotionCardSpec{}, fmt.Errorf("número inválido na barra do gráfico: %q", it)
			}
			algumNaoZero = algumNaoZero || v != 0
		}
		// Negativo vale (a barra desce do eixo zero); todas em zero o renderer recusa.
		if !algumNaoZero {
			return MotionCardSpec{}, fmt.Errorf("gráfico 3D precisa de pelo menos um valor diferente de zero")
		}
		spec.Template = "card_grafico_3d"
		spec.Items = items
	case "boneco", "stickman":
		parts := splitTrim(body, "|")
		spec.Template = "card_boneco_3d"
		if len(parts) >= 1 && parts[0] != "" {
			spec.Title = parts[0]
		}
		if len(parts) >= 2 {
			spec.Subtitle = parts[1]
		}
	default:
		return MotionCardSpec{}, fmt.Errorf("tipo de motion_dsl não suportado: %q", kind)
	}

	if spec.Title == "" && len(spec.Items) > 0 {
		spec.Title = spec.Items[0]
	}

	return spec, nil
}

var (
	reNumeroDaBarra = regexp.MustCompile(`(?i)[-+]?\d+(?:[.,]\d+)*(?:\s*(?:%|x\b|k\b|mil\b|mi\b|bi\b))?`)
	reMilharVirgula = regexp.MustCompile(`^-?\d{1,3}(,\d{3}){2,}$`)
	reMilharPonto   = regexp.MustCompile(`^-?\d{1,3}(\.\d{3})+$`)
	reDecimal       = regexp.MustCompile(`^-?\d+(\.\d+)?$`)
)

// numeroDaBarra — o valor de uma barra do grafico3d: o ÚLTIMO número do item, nas mesmas regras do
// renderer (numeroDaBarra em media/motion-renderer/cenas3d.mjs): milhar e decimal nos padrões
// brasileiro e americano e os sufixos k/mil/mi/bi. ok=false = o renderer recusaria.
func numeroDaBarra(item string) (float64, bool) {
	todos := reNumeroDaBarra.FindAllString(item, -1)
	if len(todos) == 0 {
		return 0, false
	}
	t := strings.ToLower(strings.TrimSpace(todos[len(todos)-1]))
	mult := 1.0
	for _, suf := range []struct {
		s string
		m float64
	}{{"mil", 1e3}, {"mi", 1e6}, {"bi", 1e9}, {"k", 1e3}, {"%", 1}, {"x", 1}} {
		if strings.HasSuffix(t, suf.s) {
			t, mult = strings.TrimSpace(strings.TrimSuffix(t, suf.s)), suf.m
			break
		}
	}
	t = strings.TrimPrefix(t, "+")
	ponto, virgula := strings.LastIndex(t, "."), strings.LastIndex(t, ",")
	switch {
	case ponto >= 0 && virgula >= 0:
		if ponto > virgula {
			t = strings.ReplaceAll(t, ",", "")
		} else {
			t = strings.Replace(strings.ReplaceAll(t, ".", ""), ",", ".", 1)
		}
	case virgula >= 0:
		if reMilharVirgula.MatchString(t) {
			t = strings.ReplaceAll(t, ",", "")
		} else {
			t = strings.Replace(t, ",", ".", 1)
		}
	case ponto >= 0 && reMilharPonto.MatchString(t):
		t = strings.ReplaceAll(t, ".", "")
	}
	if !reDecimal.MatchString(t) {
		return 0, false
	}
	v, err := strconv.ParseFloat(t, 64)
	return v * mult, err == nil
}

// barrasDoBody separa as barras do grafico3d pela vírgula, menos a vírgula entre dois dígitos, que é
// decimal ("Site 2,5 mil, App 3" = duas barras). Barras escritas "12,30" sem espaço viram 12,3.
func barrasDoBody(body string) []string {
	var out []string
	r := []rune(body)
	ini := 0
	for i, c := range r {
		if c != ',' {
			continue
		}
		if i > 0 && i+1 < len(r) && unicode.IsDigit(r[i-1]) && unicode.IsDigit(r[i+1]) {
			continue
		}
		if t := strings.TrimSpace(string(r[ini:i])); t != "" {
			out = append(out, t)
		}
		ini = i + 1
	}
	if t := strings.TrimSpace(string(r[ini:])); t != "" {
		out = append(out, t)
	}
	return out
}

func splitTrim(s, sep string) []string {
	var out []string
	for _, p := range strings.Split(s, sep) {
		if t := strings.TrimSpace(p); t != "" {
			out = append(out, t)
		}
	}
	return out
}

// ErrCardInvalido — diretiva recusada pelo parser (o chamador responde 422, não 5xx).
var ErrCardInvalido = errors.New("card inválido")

// RenderCardDaCena — o clipe de uma cena de card do roteiro genérico: valida a diretiva e
// renderiza com as cores do canal (nil = paleta padrão).
func (s *Service) RenderCardDaCena(ctx context.Context, dsl, caption, aspect string, dur float64, theme *StylePalette) (string, error) {
	spec, err := ParseMotionDSL(dsl, caption, aspect, dur, theme)
	if err != nil {
		return "", fmt.Errorf("%w: %v", ErrCardInvalido, err)
	}
	return s.renderMotionCard(ctx, spec)
}

// renderMotionCard envia o MotionCardSpec validado ao sidecar reachyn-motion-renderer
// e persiste o MP4 resultante via media.Client (Scality).
func (s *Service) renderMotionCard(ctx context.Context, spec MotionCardSpec) (string, error) {
	base := strings.TrimRight(strings.TrimSpace(os.Getenv("MOTION_RENDERER_URL")), "/")
	if base == "" {
		return "", fmt.Errorf("motion_card: MOTION_RENDERER_URL não configurado")
	}
	tok := strings.TrimSpace(os.Getenv("MOTION_RENDERER_TOKEN"))
	if tok == "" {
		tok = strings.TrimSpace(os.Getenv("FFMPEG_SERVICE_TOKEN"))
	}

	payload, err := json.Marshal(spec)
	if err != nil {
		return "", err
	}
	// Pior caso do renderer: 20 s × 30 fps = 600 quadros + encode + persistência.
	rctx, cancel := context.WithTimeout(ctx, 180*time.Second)
	defer cancel()
	req, err := http.NewRequestWithContext(rctx, http.MethodPost, base+"/render/motion-card", bytes.NewReader(payload))
	if err != nil {
		return "", err
	}
	req.Header.Set("Content-Type", "application/json")
	if tok != "" {
		req.Header.Set("X-Service-Token", tok)
	}

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		return "", fmt.Errorf("motion_card: renderer indisponível (%w)", err)
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(io.LimitReader(resp.Body, 50<<20))
	if resp.StatusCode != http.StatusOK {
		return "", fmt.Errorf("motion_card: renderer retornou HTTP %d: %s", resp.StatusCode, strings.TrimSpace(string(body)))
	}
	var out struct {
		URL   string `json:"url"`
		Error string `json:"error"`
	}
	if err := json.Unmarshal(body, &out); err != nil || strings.TrimSpace(out.URL) == "" {
		return "", fmt.Errorf("motion_card: resposta inválida do renderer")
	}
	return out.URL, nil
}
