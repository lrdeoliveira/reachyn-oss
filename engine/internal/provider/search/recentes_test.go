package search

import (
	"context"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestRecentesUsaBraveEDepoisTavily(t *testing.T) {
	brave := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Query().Get("freshness") != "pm" || r.URL.Query().Get("country") != "BR" || r.Header.Get("X-Subscription-Token") != "b" {
			t.Errorf("pedido ao Brave fora do contrato: %s", r.URL.RawQuery)
		}
		w.Write([]byte(`{"type":"news","results":[{"title":"A","url":"https://a.test"},{"title":"B","url":"https://b.test"},{"title":"C","url":"https://c.test"},{"title":"D","url":"https://d.test"}]}`))
	}))
	defer brave.Close()
	fora := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(429) }))
	defer fora.Close()
	tavily := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Write([]byte(`{"results":[{"title":"T","url":"https://t.test","content":"x"}]}`))
	}))
	defer tavily.Close()
	bU, tU := braveNewsURL, tavilyNewsURL
	defer func() { braveNewsURL, tavilyNewsURL = bU, tU }()

	braveNewsURL, tavilyNewsURL = brave.URL, tavily.URL
	n, am, ok := New("t", "b", "").Recentes(context.Background(), "celulares dobráveis", "br")
	if !ok || n != 4 || len(am) != 3 || am[0].Title != "A" {
		t.Fatalf("brave: n=%d amostra=%d ok=%v", n, len(am), ok)
	}

	braveNewsURL = fora.URL // Brave recusou: cai no Tavily
	n, am, ok = New("t", "b", "").Recentes(context.Background(), "celulares dobráveis", "BR")
	if !ok || n != 1 || am[0].Title != "T" {
		t.Fatalf("tavily: n=%d ok=%v", n, ok)
	}

	tavilyNewsURL = fora.URL // os dois fora: não é "zero notícias"
	if _, _, ok = New("t", "b", "").Recentes(context.Background(), "x", "BR"); ok {
		t.Fatal("sem resposta deveria dar ok=false")
	}
	if _, _, ok = New("", "", "").Recentes(context.Background(), "x", "BR"); ok {
		t.Fatal("sem chave deveria dar ok=false")
	}
}
