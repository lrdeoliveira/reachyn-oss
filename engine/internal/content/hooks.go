package content

import (
	"context"
	"encoding/json"
	"fmt"
	"strings"
	"time"
	"unicode/utf8"
)

// Hook — uma abertura alternativa para a 1ª cena do roteiro.
type Hook struct {
	Kind string `json:"kind"` // pergunta | choque | cena
	Text string `json:"text"`
}

// HooksResult — as aberturas propostas, no máximo uma por tipo.
type HooksResult struct {
	Hooks []Hook `json:"hooks"`
}

// hookKinds — os três ângulos, na ordem em que a tela mostra. São três de propósito: o que mais
// pesa na retenção é a abertura, e testar três ângulos do MESMO roteiro custa uma geração de
// texto, contra um filme inteiro para descobrir depois que o gancho era fraco.
var hookKinds = []string{"pergunta", "choque", "cena"}

const (
	hookMinChars     = 40
	hookMaxChars     = 240
	hookDefaultChars = 120
)

// OpeningHooks — propõe TRÊS aberturas para a 1ª cena, uma por ângulo (pergunta, choque, cena).
// Texto puro: nada é regenerado; quem escolhe e aplica é o operador.
//
// `maxChars` é o teto de caracteres da fala, que o chamador calcula pela duração do clipe da
// cena (a fala precisa caber no clipe, senão a montagem corta a frase no meio). Fora da faixa
// 40-240 cai no padrão de 120.
func (s *Service) OpeningHooks(ctx context.Context, brief, opening, script, lang string, maxChars int, gl GenLines) (HooksResult, error) {
	brief, opening, script = strings.TrimSpace(brief), strings.TrimSpace(opening), strings.TrimSpace(script)
	if brief == "" && opening == "" && script == "" {
		return HooksResult{}, fmt.Errorf("ganchos: roteiro vazio")
	}
	if maxChars < hookMinChars || maxChars > hookMaxChars {
		maxChars = hookDefaultChars
	}
	ctx, cancel := context.WithTimeout(ctx, 90*time.Second)
	defer cancel()

	langRule := "Write every hook in English."
	if lang == "" || lang == "pt-BR" {
		langRule = "Write every hook in BRAZILIAN PORTUGUESE (PT-BR), natural spoken register."
	}
	sys := fmt.Sprintf(`You write the OPENING LINE (the hook) of a short narrated video. You receive the idea, the current opening line and the rest of the script. Propose exactly THREE alternative opening lines for the SAME script, one per angle:
- "pergunta": an open question or curiosity gap the rest of the script answers.
- "choque": a counterintuitive statement, or the most striking number or fact ALREADY PRESENT in the script.
- "cena": in medias res — drop the viewer into a concrete moment, with a subject and an action.
Rules: each line is spoken narration, one sentence, at most %d characters including spaces. It must lead naturally into the second line of the script, so the rest of the script stays valid as written. Use ONLY facts that are in the script or the idea: never invent numbers, names, dates or claims. No clickbait that the script does not pay off. No hashtags, no emoji, no quotes around the line. The three lines must differ from each other and from the current opening.
Output ONLY JSON {"hooks":[{"kind":"pergunta","text":"..."},{"kind":"choque","text":"..."},{"kind":"cena","text":"..."}]}, no markdown fences. %s %s`, maxChars, langRule, antiInjectionRule)
	user := "Idea:\n" + clip(brief, 800) + "\n\nCurrent opening line:\n" + clip(opening, 600) + "\n\nRest of the script:\n" + clip(script, 3000)

	raw, err := s.genTextOrdered(ctx, gl.WithDefaults().Text, sys, user, 1500, true, storyMinimaxModel)
	if err != nil {
		return HooksResult{}, err
	}
	var o HooksResult
	if err := json.Unmarshal([]byte(extractJSON(raw)), &o); err != nil {
		return HooksResult{}, fmt.Errorf("ganchos: o modelo não retornou JSON válido")
	}
	o.Hooks = normalizeHooks(o.Hooks, opening, maxChars)
	if len(o.Hooks) == 0 {
		return HooksResult{}, fmt.Errorf("ganchos: nenhuma abertura utilizável")
	}
	return o, nil
}

// normalizeHooks — o que o modelo devolve não é confiável na forma: tipo fora da lista, tipo
// repetido, linha vazia, a própria abertura atual devolvida como "alternativa", ou linha maior
// que o teto. Aqui sobra no máximo uma linha por tipo conhecido, na ordem de hookKinds.
//
// Linha acima do teto é DESCARTADA, não cortada: cortar no meio produz uma frase quebrada, que
// é pior do que mostrar duas opções em vez de três. A folga de 15% existe porque o modelo conta
// caracteres de forma aproximada e a tela já avisa quando a fala não cabe no clipe.
func normalizeHooks(in []Hook, opening string, maxChars int) []Hook {
	limite := maxChars + maxChars*15/100
	atual := strings.ToLower(strings.TrimSpace(opening))
	porTipo := map[string]string{}
	for _, h := range in {
		kind := strings.ToLower(strings.TrimSpace(h.Kind))
		text := strings.TrimSpace(strings.ReplaceAll(stripCJK(h.Text), "\n", " "))
		text = strings.Trim(text, "\"“”'")
		if text == "" || utf8.RuneCountInString(text) > limite {
			continue
		}
		if atual != "" && strings.ToLower(text) == atual {
			continue
		}
		if _, visto := porTipo[kind]; visto {
			continue
		}
		porTipo[kind] = text
	}
	out := make([]Hook, 0, len(hookKinds))
	for _, k := range hookKinds {
		if t, ok := porTipo[k]; ok {
			out = append(out, Hook{Kind: k, Text: t})
		}
	}
	return out
}
