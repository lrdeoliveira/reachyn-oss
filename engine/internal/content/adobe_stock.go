package content

import (
	"context"
	"encoding/json"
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

var adobeStockBaseURL = "https://stock.adobe.io/Rest/Media/1/Search/Files"

// SearchAdobeStock busca no Adobe Stock (ADOBE_STOCK_API_KEY). Os arquivos devolvidos são
// prévias COM marca d'água (comp/preview): servem de referência e para aprovar a escolha;
// o uso final exige licenciar o arquivo na Adobe (DetailsURL leva à página de licença).
func SearchAdobeStock(ctx context.Context, query, kind, orientation string, perPage int) ([]StockMediaItem, error) {
	key := strings.TrimSpace(os.Getenv("ADOBE_STOCK_API_KEY"))
	if key == "" {
		return nil, fmt.Errorf("Adobe Stock não configurado (defina ADOBE_STOCK_API_KEY)")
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

	params := url.Values{}
	params.Set("locale", "pt_BR")
	params.Set("search_parameters[words]", q)
	params.Set("search_parameters[limit]", strconv.Itoa(perPage))
	if k == "video" {
		params.Set("search_parameters[filters][content_type:video]", "1")
	} else {
		params.Set("search_parameters[filters][content_type:photo]", "1")
		if orientation == "horizontal" || orientation == "vertical" {
			params.Set("search_parameters[filters][orientation]", orientation)
		}
	}
	for _, col := range []string{"id", "title", "width", "height", "thumbnail_url", "comp_url", "video_preview_url", "duration", "details_url"} {
		params.Add("result_columns[]", col)
	}

	product := strings.TrimSpace(os.Getenv("ADOBE_STOCK_PRODUCT"))
	if product == "" {
		product = "Reachyn/1.0"
	}

	client := &http.Client{Timeout: 12 * time.Second}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, adobeStockBaseURL+"?"+params.Encode(), nil)
	if err != nil {
		return nil, err
	}
	req.Header.Set("x-api-key", key)
	req.Header.Set("x-product", product)
	resp, err := client.Do(req)
	if err != nil {
		log.Printf("adobe stock: busca falhou: %v", unwrapURLErr(err))
		return nil, fmt.Errorf("busca no Adobe Stock falhou (serviço indisponível)")
	}
	defer resp.Body.Close()
	body, _ := io.ReadAll(io.LimitReader(resp.Body, 2<<20))
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("Adobe Stock retornou HTTP %d", resp.StatusCode)
	}

	var raw struct {
		Files []struct {
			ID              json.Number `json:"id"`
			Title           string      `json:"title"`
			Width           int         `json:"width"`
			Height          int         `json:"height"`
			ThumbnailURL    string      `json:"thumbnail_url"`
			CompURL         string      `json:"comp_url"`
			VideoPreviewURL string      `json:"video_preview_url"`
			Duration        float64     `json:"duration"` // milissegundos
			DetailsURL      string      `json:"details_url"`
		} `json:"files"`
	}
	if err := json.Unmarshal(body, &raw); err != nil {
		return nil, fmt.Errorf("Adobe Stock: resposta inválida (%w)", err)
	}

	out := make([]StockMediaItem, 0, len(raw.Files))
	for _, f := range raw.Files {
		media := f.CompURL
		if k == "video" && f.VideoPreviewURL != "" {
			media = f.VideoPreviewURL
		}
		if media == "" {
			continue
		}
		out = append(out, StockMediaItem{
			ID:          f.ID.String(),
			Kind:        k,
			Provider:    "adobe",
			PreviewURL:  f.ThumbnailURL,
			MediaURL:    media,
			Width:       f.Width,
			Height:      f.Height,
			Duration:    int(f.Duration / 1000),
			Tags:        f.Title,
			DetailsURL:  f.DetailsURL,
			Watermarked: true,
		})
	}
	return out, nil
}
