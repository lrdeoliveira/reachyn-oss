package content

import (
	"context"
	"encoding/json"
	"fmt"
	"github.com/redfoxcode/reachyn/engine/internal/provider/search"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"
)

var ytSuggestBaseURL = "https://suggestqueries.google.com/complete/search"

// SuggestYouTubeTopics busca perguntas e temas de alta intenção no YouTube Autocomplete
// (sem chave de API), deduplica e remove temas já presentes no backlog (`exclude`).
func SuggestYouTubeTopics(ctx context.Context, seed, lang string, exclude []string, limit int) ([]string, error) {
	base := strings.TrimSpace(seed)
	if base == "" {
		return nil, fmt.Errorf("informe um nicho ou tema-semente")
	}
	if limit <= 0 || limit > 40 {
		limit = 20
	}
	hl := strings.TrimSpace(lang)
	if hl == "" {
		hl = "pt"
	}

	seen := map[string]bool{}
	for _, ex := range exclude {
		if n := normalizeForMatch(ex); n != "" {
			seen[n] = true
		}
	}

	queries := []string{base}
	if strings.HasPrefix(strings.ToLower(hl), "en") {
		queries = append(queries, "how "+base, "why "+base, "what if "+base)
	} else {
		queries = append(queries, "como "+base, "por que "+base, "o que acontece se "+base)
	}

	var out []string
	client := &http.Client{Timeout: 8 * time.Second}

	for _, q := range queries {
		if len(out) >= limit {
			break
		}
		u := fmt.Sprintf("%s?client=firefox&ds=yt&hl=%s&q=%s",
			ytSuggestBaseURL, url.QueryEscape(hl), url.QueryEscape(q))
		req, err := http.NewRequestWithContext(ctx, http.MethodGet, u, nil)
		if err != nil {
			continue
		}
		req.Header.Set("User-Agent", "Mozilla/5.0")
		resp, err := client.Do(req)
		if err != nil {
			continue
		}
		body, _ := io.ReadAll(io.LimitReader(resp.Body, 256*1024))
		resp.Body.Close()
		if resp.StatusCode != http.StatusOK {
			continue
		}
		for _, sug := range ParseSuggestResponse(body) {
			n := normalizeForMatch(sug)
			if n == "" || seen[n] {
				continue
			}
			seen[n] = true
			out = append(out, sug)
			if len(out) >= limit {
				break
			}
		}
	}

	return out, nil
}

// ParseSuggestResponse lê o array JSON devolvido por client=firefox&ds=yt: ["query", ["s1","s2",...]].
func ParseSuggestResponse(raw []byte) []string {
	var arr []json.RawMessage
	if err := json.Unmarshal(raw, &arr); err != nil || len(arr) < 2 {
		return nil
	}
	var items []string
	if err := json.Unmarshal(arr[1], &items); err != nil {
		return nil
	}
	var clean []string
	for _, it := range items {
		if t := strings.TrimSpace(it); t != "" {
			clean = append(clean, t)
		}
	}
	return clean
}

// EmAlta — sinais de procura de um tema: notícias do último mês e vídeos fora da curva.
type EmAlta struct {
	Topic    string   `json:"topic"`
	Recentes int      `json:"recentes"`
	Medido   bool     `json:"medido"` // false = a busca de notícias não respondeu (não é zero)
	Amostra  []Source `json:"amostra"`
	// Vídeos dos últimos 90 dias, do maior multiplicador (views / inscritos) para o menor.
	Videos       []search.ForaDaCurva `json:"videos"`
	MedidoVideos bool                 `json:"medido_videos"` // false = sem chave ou a API não respondeu
}

// TopicsTrend mede, para até 5 temas, as notícias recentes e os vídeos fora da curva.
func (s *Service) TopicsTrend(ctx context.Context, topics []string, pais, idioma string, keys map[string]string) []EmAlta {
	cl := s.search
	if len(keys) > 0 {
		cl = s.search.With(keys)
	}
	if len(topics) > 5 {
		topics = topics[:5]
	}
	out := make([]EmAlta, 0, len(topics))
	for _, t := range topics {
		n, am, ok := cl.Recentes(ctx, t, pais)
		e := EmAlta{Topic: t, Recentes: n, Medido: ok, Amostra: []Source{}, Videos: []search.ForaDaCurva{}}
		for _, r := range am {
			e.Amostra = append(e.Amostra, Source{Title: r.Title, URL: r.URL, Source: r.Source})
		}
		if vs, okV := cl.ForaDaCurva(ctx, t, pais, idioma, 90); okV {
			e.MedidoVideos = true
			if len(vs) > 3 {
				vs = vs[:3]
			}
			e.Videos = vs
		}
		out = append(out, e)
	}
	return out
}
