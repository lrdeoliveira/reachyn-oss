package search

import (
	"context"
	"encoding/json"
	"html"
	"net/http"
	"net/url"
	"sort"
	"strconv"
	"strings"
	"time"
)

// Endereço da API de dados do YouTube (variável para o teste trocar por um servidor local).
var youtubeAPI = "https://www.googleapis.com/youtube/v3"

// ComYouTube liga a prova de procura por vídeos fora da curva. Chave vazia = desligada.
func (c *Client) ComYouTube(chave string) *Client {
	c.youtube = strings.TrimSpace(chave)
	return c
}

// ForaDaCurva — um vídeo recente do tema e o quanto ele passou do tamanho do canal.
type ForaDaCurva struct {
	Title         string  `json:"title"`
	Channel       string  `json:"channel"`
	URL           string  `json:"url"`
	Views         int64   `json:"views"`
	Inscritos     int64   `json:"inscritos"`
	Multiplicador float64 `json:"multiplicador"` // views / inscritos do canal
}

// Canal menor que isto distorce a conta (qualquer vídeo vira "10 vezes o canal").
const inscritosMinimos = 1000

// ForaDaCurva busca os vídeos mais vistos do tema nos últimos `dias` e devolve, do maior
// multiplicador para o menor, os de canais com inscritos visíveis. Gasta 102 de cota por
// chamada (busca 100 + vídeos 1 + canais 1). ok=false: sem chave ou a API não respondeu.
func (c *Client) ForaDaCurva(ctx context.Context, q, pais, idioma string, dias int) (out []ForaDaCurva, ok bool) {
	q = strings.TrimSpace(q)
	if c.youtube == "" || q == "" {
		return nil, false
	}
	if dias <= 0 {
		dias = 90
	}
	v := url.Values{
		"part": {"snippet"}, "type": {"video"}, "order": {"viewCount"}, "maxResults": {"15"}, "q": {q},
		"publishedAfter": {time.Now().UTC().AddDate(0, 0, -dias).Format(time.RFC3339)},
	}
	if len(pais) == 2 {
		v.Set("regionCode", strings.ToUpper(pais))
	}
	if idioma != "" {
		v.Set("relevanceLanguage", idioma)
	}
	var busca struct {
		Items []struct {
			ID struct {
				VideoID string `json:"videoId"`
			} `json:"id"`
			Snippet struct {
				Title        string `json:"title"`
				ChannelID    string `json:"channelId"`
				ChannelTitle string `json:"channelTitle"`
			} `json:"snippet"`
		} `json:"items"`
	}
	if !c.youtubeGet(ctx, "/search", v, &busca) {
		return nil, false
	}
	if len(busca.Items) == 0 {
		return []ForaDaCurva{}, true
	}
	var ids, canais []string
	visto := map[string]bool{}
	for _, it := range busca.Items {
		if it.ID.VideoID == "" {
			continue
		}
		ids = append(ids, it.ID.VideoID)
		if !visto[it.Snippet.ChannelID] {
			visto[it.Snippet.ChannelID] = true
			canais = append(canais, it.Snippet.ChannelID)
		}
	}
	type estat struct {
		Items []struct {
			ID         string `json:"id"`
			Statistics struct {
				ViewCount             string `json:"viewCount"`
				SubscriberCount       string `json:"subscriberCount"`
				HiddenSubscriberCount bool   `json:"hiddenSubscriberCount"`
			} `json:"statistics"`
		} `json:"items"`
	}
	var vs, cs estat
	if !c.youtubeGet(ctx, "/videos", url.Values{"part": {"statistics"}, "id": {strings.Join(ids, ",")}}, &vs) ||
		!c.youtubeGet(ctx, "/channels", url.Values{"part": {"statistics"}, "id": {strings.Join(canais, ",")}, "maxResults": {"50"}}, &cs) {
		return nil, false
	}
	views, subs := map[string]int64{}, map[string]int64{}
	for _, it := range vs.Items {
		views[it.ID], _ = strconv.ParseInt(it.Statistics.ViewCount, 10, 64)
	}
	for _, it := range cs.Items {
		if !it.Statistics.HiddenSubscriberCount {
			subs[it.ID], _ = strconv.ParseInt(it.Statistics.SubscriberCount, 10, 64)
		}
	}
	out = []ForaDaCurva{}
	for _, it := range busca.Items {
		s, vw := subs[it.Snippet.ChannelID], views[it.ID.VideoID]
		if s < inscritosMinimos || vw <= 0 {
			continue
		}
		out = append(out, ForaDaCurva{
			Title: clip(html.UnescapeString(it.Snippet.Title), 160), Channel: clip(html.UnescapeString(it.Snippet.ChannelTitle), 80),
			URL: "https://www.youtube.com/watch?v=" + it.ID.VideoID, Views: vw, Inscritos: s,
			Multiplicador: float64(int(float64(vw)/float64(s)*10+0.5)) / 10,
		})
	}
	sort.SliceStable(out, func(i, j int) bool { return out[i].Multiplicador > out[j].Multiplicador })
	return out, true
}

func (c *Client) youtubeGet(ctx context.Context, caminho string, v url.Values, destino any) bool {
	req, _ := http.NewRequestWithContext(ctx, http.MethodGet, youtubeAPI+caminho+"?"+v.Encode(), nil)
	req.Header.Set("X-goog-api-key", c.youtube) // a chave vai no cabeçalho, nunca na URL
	req.Header.Set("Accept", "application/json")
	resp, err := c.http.Do(req)
	if err != nil {
		return false
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return false
	}
	return json.NewDecoder(resp.Body).Decode(destino) == nil
}
