package content

import (
	"fmt"
	"net/url"
	"strings"
	"unicode"
	"unicode/utf8"
)

// ValidationIssue representa um achado estruturado (blocker ou warning) por cena (1-based; 0 = global).
type ValidationIssue struct {
	SceneIndex int    `json:"sceneIndex"`
	Severity   string `json:"severity"` // "blocker" | "warning"
	Code       string `json:"code"`
	Message    string `json:"message"`
	Term       string `json:"term,omitempty"`
}

// ScriptReviewResult é o retorno do gate de revisão/conformidade de roteiro.
type ScriptReviewResult struct {
	OK       bool              `json:"ok"`
	Blockers []ValidationIssue `json:"blockers"`
	Warnings []ValidationIssue `json:"warnings"`
}

const defaultMaxCharsPerScene = 260

// ValidateVoxCenas valida as cenas do Vox antes da montagem pesada (/v1/voxassemble).
// Retorna todos os achados (blockers e warnings) indexados por cena (1-based).
func ValidateVoxCenas(cenas []VoxCenaPronta, narration bool) []ValidationIssue {
	var issues []ValidationIssue
	if len(cenas) < 2 || len(cenas) > 12 {
		issues = append(issues, ValidationIssue{
			SceneIndex: 0,
			Severity:   "blocker",
			Code:       "scene_count_invalid",
			Message:    "monte de 2 a 12 cenas",
		})
		return issues
	}

	for i, c := range cenas {
		idx := i + 1
		isMotionCard := strings.EqualFold(strings.TrimSpace(c.SceneType), "motion_card")
		clip := strings.TrimSpace(c.ClipURL)
		if isMotionCard {
			if _, err := ParseMotionDSL(c.MotionDSL, c.Caption, "9:16", c.Duration, nil); err != nil {
				issues = append(issues, ValidationIssue{
					SceneIndex: idx,
					Severity:   "blocker",
					Code:       "motion_dsl_invalid",
					Message:    fmt.Sprintf("cena %d (motion_card) inválida: %s", idx, err.Error()),
				})
			}
		} else if clip == "" {
			issues = append(issues, ValidationIssue{
				SceneIndex: idx,
				Severity:   "blocker",
				Code:       "clip_url_missing",
				Message:    fmt.Sprintf("cena %d sem clip_url", idx),
			})
		} else if !isHTTPURL(clip) {
			issues = append(issues, ValidationIssue{
				SceneIndex: idx,
				Severity:   "blocker",
				Code:       "clip_url_invalid",
				Message:    fmt.Sprintf("cena %d tem clip_url inválida", idx),
			})
		}

		if imgB := strings.TrimSpace(c.ImageBURL); imgB != "" && !isHTTPURL(imgB) {
			issues = append(issues, ValidationIssue{
				SceneIndex: idx,
				Severity:   "blocker",
				Code:       "image_b_url_invalid",
				Message:    fmt.Sprintf("cena %d tem image_b_url inválida", idx),
			})
		}

		script := strings.TrimSpace(c.Script)
		caption := strings.TrimSpace(c.Caption)
		if narration && script == "" && caption == "" {
			issues = append(issues, ValidationIssue{
				SceneIndex: idx,
				Severity:   "blocker",
				Code:       "script_missing",
				Message:    fmt.Sprintf("cena %d sem texto de narração (script/caption)", idx),
			})
		}

		if utf8.RuneCountInString(script) > 280 {
			issues = append(issues, ValidationIssue{
				SceneIndex: idx,
				Severity:   "warning",
				Code:       "script_too_long",
				Message:    fmt.Sprintf("cena %d com fala longa (%d caracteres)", idx, utf8.RuneCountInString(script)),
			})
		}
	}

	return issues
}

// BlockersOf filtra apenas os achados com severity == "blocker".
func BlockersOf(issues []ValidationIssue) []ValidationIssue {
	var out []ValidationIssue
	for _, it := range issues {
		if it.Severity == "blocker" {
			out = append(out, it)
		}
	}
	return out
}

var weakOpenings = []string{
	"ola pessoal",
	"oi pessoal",
	"fala galera",
	"bom dia",
	"boa tarde",
	"boa noite",
	"neste video",
	"nesse video",
	"hoje vamos falar",
	"a mesma",
	"por isso",
}

var weakClosingMarkers = []string{
	"mas",
	"porem",
	"contudo",
	"entretanto",
}

// ReviewScript executa o gate rápido de conformidade ("nunca diga") e ritmo/estrutura
// nas falas do roteiro antes da etapa de Mídia.
func ReviewScript(scripts []string, nuncaDiga []string, maxCharsPerScene int) ScriptReviewResult {
	if maxCharsPerScene <= 0 {
		maxCharsPerScene = defaultMaxCharsPerScene
	}

	res := ScriptReviewResult{
		OK:       true,
		Blockers: []ValidationIssue{},
		Warnings: []ValidationIssue{},
	}

	if len(scripts) == 0 {
		res.Blockers = append(res.Blockers, ValidationIssue{
			SceneIndex: 0,
			Severity:   "blocker",
			Code:       "scripts_empty",
			Message:    "nenhuma fala informada para revisão",
		})
		res.OK = false
		return res
	}

	type normTerm struct {
		raw  string
		norm string
	}
	var forbidden []normTerm
	for _, raw := range nuncaDiga {
		r := strings.TrimSpace(raw)
		if r == "" {
			continue
		}
		if n := normalizeForMatch(r); n != "" {
			forbidden = append(forbidden, normTerm{raw: r, norm: n})
		}
	}

	for i, s := range scripts {
		idx := i + 1
		trimmed := strings.TrimSpace(s)
		if trimmed == "" {
			res.Warnings = append(res.Warnings, ValidationIssue{
				SceneIndex: idx,
				Severity:   "warning",
				Code:       "script_empty",
				Message:    fmt.Sprintf("cena %d está sem fala", idx),
			})
			continue
		}

		normText := normalizeForMatch(trimmed)

		for _, ft := range forbidden {
			if containsWordSequence(normText, ft.norm) {
				res.Blockers = append(res.Blockers, ValidationIssue{
					SceneIndex: idx,
					Severity:   "blocker",
					Code:       "forbidden_term",
					Message:    fmt.Sprintf("cena %d usa termo da lista 'nunca diga': %q", idx, ft.raw),
					Term:       ft.raw,
				})
			}
		}

		chars := utf8.RuneCountInString(trimmed)
		if chars > maxCharsPerScene {
			res.Warnings = append(res.Warnings, ValidationIssue{
				SceneIndex: idx,
				Severity:   "warning",
				Code:       "script_too_long",
				Message:    fmt.Sprintf("cena %d passa do limite recomendado (%d/%d caracteres)", idx, chars, maxCharsPerScene),
			})
		}

		if i == 0 {
			for _, open := range weakOpenings {
				if strings.HasPrefix(normText, open+" ") || normText == open {
					res.Warnings = append(res.Warnings, ValidationIssue{
						SceneIndex: idx,
						Severity:   "warning",
						Code:       "weak_opening",
						Message:    fmt.Sprintf("cena 1 abre com saudação ou referência solta (%q) — comece direto no gancho", open),
						Term:       open,
					})
					break
				}
			}
		}

		if i == len(scripts)-1 {
			for _, mk := range weakClosingMarkers {
				if containsWordSequence(normText, mk) {
					res.Warnings = append(res.Warnings, ValidationIssue{
						SceneIndex: idx,
						Severity:   "warning",
						Code:       "weak_closing",
						Message:    fmt.Sprintf("última cena contém ressalva (%q) — feche com conclusão direta", mk),
						Term:       mk,
					})
					break
				}
			}
		}
	}

	res.OK = len(res.Blockers) == 0
	return res
}

func isHTTPURL(raw string) bool {
	u, err := url.Parse(raw)
	if err != nil {
		return false
	}
	return (u.Scheme == "http" || u.Scheme == "https") && u.Host != ""
}

func normalizeForMatch(s string) string {
	var b strings.Builder
	b.Grow(len(s))
	lastSpace := true
	for _, r := range strings.ToLower(s) {
		r = foldAccent(r)
		if unicode.IsLetter(r) || unicode.IsDigit(r) {
			b.WriteRune(r)
			lastSpace = false
		} else if !lastSpace {
			b.WriteByte(' ')
			lastSpace = true
		}
	}
	return strings.TrimSpace(b.String())
}

func foldAccent(r rune) rune {
	switch r {
	case 'á', 'à', 'â', 'ã', 'ä':
		return 'a'
	case 'é', 'è', 'ê', 'ë':
		return 'e'
	case 'í', 'ì', 'î', 'ï':
		return 'i'
	case 'ó', 'ò', 'ô', 'õ', 'ö':
		return 'o'
	case 'ú', 'ù', 'û', 'ü':
		return 'u'
	case 'ç':
		return 'c'
	case 'ñ':
		return 'n'
	default:
		return r
	}
}

func containsWordSequence(normHaystack, normNeedle string) bool {
	if normHaystack == "" || normNeedle == "" {
		return false
	}
	return strings.Contains(" "+normHaystack+" ", " "+normNeedle+" ")
}
