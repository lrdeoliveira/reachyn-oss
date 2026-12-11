package content

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"strings"
	"time"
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

func splitTrim(s, sep string) []string {
	var out []string
	for _, p := range strings.Split(s, sep) {
		if t := strings.TrimSpace(p); t != "" {
			out = append(out, t)
		}
	}
	return out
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
	rctx, cancel := context.WithTimeout(ctx, 45*time.Second)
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
