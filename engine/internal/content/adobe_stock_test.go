package content

import (
	"context"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestSearchAdobeStock_VideoComHeadersEMarcaDagua(t *testing.T) {
	var gotKey, gotProduct, gotVideoFilter string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		gotKey = r.Header.Get("x-api-key")
		gotProduct = r.Header.Get("x-product")
		gotVideoFilter = r.URL.Query().Get("search_parameters[filters][content_type:video]")
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"nb_results":1,"files":[{"id":123456,"title":"Ocean waves","width":1920,"height":1080,"thumbnail_url":"https://t.example/t.jpg","comp_url":"https://c.example/c.jpg","video_preview_url":"https://v.example/p.mp4","duration":12500,"details_url":"https://stock.adobe.com/123456"}]}`))
	}))
	defer srv.Close()

	orig := adobeStockBaseURL
	adobeStockBaseURL = srv.URL
	defer func() { adobeStockBaseURL = orig }()
	t.Setenv("ADOBE_STOCK_API_KEY", "adobe-test")

	items, err := SearchStock(context.Background(), "adobe", "ocean", "video", "", 6)
	if err != nil || len(items) != 1 {
		t.Fatalf("resultado inesperado: %+v err=%v", items, err)
	}
	it := items[0]
	if it.Provider != "adobe" || !it.Watermarked || it.MediaURL != "https://v.example/p.mp4" || it.Duration != 12 || it.ID != "123456" || it.DetailsURL == "" {
		t.Fatalf("item adobe mal mapeado: %+v", it)
	}
	if gotKey != "adobe-test" || gotProduct == "" || gotVideoFilter != "1" {
		t.Fatalf("headers/filtro errados: key=%q product=%q filtro=%q", gotKey, gotProduct, gotVideoFilter)
	}
}

func TestSearchAdobeStock_SemChave(t *testing.T) {
	t.Setenv("ADOBE_STOCK_API_KEY", "")
	if _, err := SearchStock(context.Background(), "adobe", "ocean", "image", "", 6); err == nil {
		t.Fatal("esperava erro sem ADOBE_STOCK_API_KEY")
	}
}
