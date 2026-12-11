package content

import (
	"context"
	"encoding/json"
	"fmt"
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
