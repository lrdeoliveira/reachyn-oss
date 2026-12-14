package search

import (
	"context"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestForaDaCurvaCalculaMultiplicadorEOrdena(t *testing.T) {
	chamadas := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		chamadas++
		if r.Header.Get("X-goog-api-key") != "k" || strings.Contains(r.URL.RawQuery, "key=") {
			t.Errorf("a chave deve ir só no cabeçalho: %s", r.URL.RawQuery)
		}
		switch r.URL.Path {
		case "/search":
			q := r.URL.Query()
			if q.Get("order") != "viewCount" || q.Get("regionCode") != "BR" || q.Get("publishedAfter") == "" {
				t.Errorf("busca fora do contrato: %s", r.URL.RawQuery)
			}
			w.Write([]byte(`{"items":[
				{"id":{"videoId":"v1"},"snippet":{"title":"Grande canal","channelId":"c1","channelTitle":"Canal 1"}},
				{"id":{"videoId":"v2"},"snippet":{"title":"Estourou &#39;de vez&#39;","channelId":"c2","channelTitle":"Canal 2"}},
				{"id":{"videoId":"v3"},"snippet":{"title":"Canal minúsculo","channelId":"c3","channelTitle":"Canal 3"}},
				{"id":{"videoId":"v4"},"snippet":{"title":"Inscritos ocultos","channelId":"c4","channelTitle":"Canal 4"}}]}`))
		case "/videos":
			w.Write([]byte(`{"items":[{"id":"v1","statistics":{"viewCount":"500000"}},{"id":"v2","statistics":{"viewCount":"90000"}},{"id":"v3","statistics":{"viewCount":"50000"}},{"id":"v4","statistics":{"viewCount":"70000"}}]}`))
		case "/channels":
			w.Write([]byte(`{"items":[{"id":"c1","statistics":{"subscriberCount":"1000000"}},{"id":"c2","statistics":{"subscriberCount":"10000"}},{"id":"c3","statistics":{"subscriberCount":"50"}},{"id":"c4","statistics":{"hiddenSubscriberCount":true,"subscriberCount":"0"}}]}`))
		}
	}))
	defer srv.Close()
	antes := youtubeAPI
	youtubeAPI = srv.URL
	defer func() { youtubeAPI = antes }()

	out, ok := New("", "", "").ComYouTube("k").ForaDaCurva(context.Background(), "tema", "br", "pt", 90)
	if !ok || len(out) != 2 || chamadas != 3 {
		t.Fatalf("ok=%v itens=%d chamadas=%d", ok, len(out), chamadas)
	}
	if out[0].Title != "Estourou 'de vez'" || out[0].Multiplicador != 9 || out[1].Multiplicador != 0.5 {
		t.Fatalf("ordem ou conta errada: %+v", out)
	}
	if _, ok := New("", "", "").ForaDaCurva(context.Background(), "tema", "BR", "pt", 90); ok {
		t.Fatal("sem chave deveria dar ok=false")
	}
	if c := New("", "", "").ComYouTube("k").With(map[string]string{"brave": "x"}); c.youtube != "k" {
		t.Fatal("With perdeu a chave do YouTube")
	}
}
