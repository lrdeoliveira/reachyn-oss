package content

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log"
	"net/http"
	"net/url"
	"os"
	"strconv"
	"strings"
	"time"
)

// StockMediaItem representa um item de banco de mídia livre (vídeo ou imagem).
type StockMediaItem struct {
	ID          string `json:"id"`
	Kind        string `json:"kind"`     // "video" | "image"
	Provider    string `json:"provider"` // "pixabay" | "adobe"
	PreviewURL  string `json:"previewUrl"`
	MediaURL    string `json:"mediaUrl"`
	Width       int    `json:"width"`
	Height      int    `json:"height"`
	Duration    int    `json:"duration,omitempty"`
	Tags        string `json:"tags"`
	DetailsURL  string `json:"detailsUrl,omitempty"`  // página do arquivo na fonte (licença, no Adobe)
	Watermarked bool   `json:"watermarked,omitempty"` // true = prévia com marca d'água (exige licença)
}

// SearchStock escolhe a fonte do banco de mídia: "adobe" (Adobe Stock) ou "pixabay" (padrão).
func SearchStock(ctx context.Context, provider, query, kind, orientation string, perPage int) ([]StockMediaItem, error) {
	if strings.EqualFold(strings.TrimSpace(provider), "adobe") {
		return SearchAdobeStock(ctx, query, kind, orientation, perPage)
	}
	return SearchStockMedia(ctx, query, kind, orientation, perPage)
}

var pixabayBaseURL = "https://pixabay.com/api"

// SearchStockMedia busca B-roll (vídeo) ou imagens livres de direitos via chave PIXABAY_API_KEY.
func SearchStockMedia(ctx context.Context, query, kind, orientation string, perPage int) ([]StockMediaItem, error) {
	key := strings.TrimSpace(os.Getenv("PIXABAY_API_KEY"))
	if key == "" {
		return nil, fmt.Errorf("banco de mídia livre não configurado (defina PIXABAY_API_KEY)")
	}
	q := strings.TrimSpace(query)
	if q == "" {
		return nil, fmt.Errorf("informe um termo de busca")
	}
	if perPage <= 0 || perPage > 24 {
		perPage = 12
	}
	k := strings.ToLower(strings.TrimSpace(kind))
	if k != "image" {
		k = "video"
	}

	endpoint := pixabayBaseURL + "/videos/"
	if k == "image" {
		endpoint = pixabayBaseURL + "/"
	}
	params := url.Values{
		"key":        {key},
		"q":          {q},
		"per_page":   {strconv.Itoa(perPage)},
		"safesearch": {"true"},
	}
	if k == "image" && (orientation == "horizontal" || orientation == "vertical") {
		params.Set("orientation", orientation)
	}

	client := &http.Client{Timeout: 12 * time.Second}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, endpoint+"?"+params.Encode(), nil)
	if err != nil {
		return nil, fmt.Errorf("busca no banco de mídia: pedido inválido")
	}
	resp, err := client.Do(req)
	if err != nil {
		// NUNCA envolver err: o *url.Error carrega a URL com key= e a mensagem chega ao navegador.
		log.Printf("pixabay: busca falhou: %v", unwrapURLErr(err))
		return nil, fmt.Errorf("busca no banco de mídia falhou (serviço indisponível)")
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(io.LimitReader(resp.Body, 2<<20))
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("banco de mídia retornou HTTP %d", resp.StatusCode)
	}

	if k == "image" {
		var raw struct {
			Hits []struct {
				ID          int    `json:"id"`
				PreviewURL  string `json:"webformatURL"`
				LargeURL    string `json:"largeImageURL"`
				ImageWidth  int    `json:"imageWidth"`
				ImageHeight int    `json:"imageHeight"`
				Tags        string `json:"tags"`
			} `json:"hits"`
		}
		if err := json.Unmarshal(body, &raw); err != nil {
			return nil, err
		}
		out := make([]StockMediaItem, 0, len(raw.Hits))
		for _, h := range raw.Hits {
			if h.LargeURL == "" {
				continue
			}
			out = append(out, StockMediaItem{
				ID:         strconv.Itoa(h.ID),
				Kind:       "image",
				Provider:   "pixabay",
				PreviewURL: h.PreviewURL,
				MediaURL:   h.LargeURL,
				Width:      h.ImageWidth,
				Height:     h.ImageHeight,
				Tags:       h.Tags,
			})
		}
		return out, nil
	}

	var raw struct {
		Hits []struct {
			ID       int    `json:"id"`
			Duration int    `json:"duration"`
			Tags     string `json:"tags"`
			Videos   struct {
				Medium struct {
					URL       string `json:"url"`
					Width     int    `json:"width"`
					Height    int    `json:"height"`
					Thumbnail string `json:"thumbnail"`
				} `json:"medium"`
				Large struct {
					URL       string `json:"url"`
					Width     int    `json:"width"`
					Height    int    `json:"height"`
					Thumbnail string `json:"thumbnail"`
				} `json:"large"`
			} `json:"videos"`
		} `json:"hits"`
	}
	if err := json.Unmarshal(body, &raw); err != nil {
		return nil, err
	}
	out := make([]StockMediaItem, 0, len(raw.Hits))
	for _, h := range raw.Hits {
		v := h.Videos.Medium
		if v.URL == "" {
			v = h.Videos.Large
		}
		if v.URL == "" {
			continue
		}
		out = append(out, StockMediaItem{
			ID:         strconv.Itoa(h.ID),
			Kind:       "video",
			Provider:   "pixabay",
			PreviewURL: v.Thumbnail,
			MediaURL:   v.URL,
			Width:      v.Width,
			Height:     v.Height,
			Duration:   h.Duration,
			Tags:       h.Tags,
		})
	}
	return out, nil
}

// unwrapURLErr devolve o erro interno de um *url.Error (sem a URL, que traz a chave).
func unwrapURLErr(err error) error {
	var ue *url.Error
	if errors.As(err, &ue) && ue.Err != nil {
		return ue.Err
	}

	return err
}
