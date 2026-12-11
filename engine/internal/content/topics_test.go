package content

import (
	"context"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestSuggestYouTubeTopics_DeduplicaEFiltraBacklog(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`["oceano",["Por que o mar recua antes de um tsunami","Fossas Marianas","fossas marianas","Lula colossal vs cachalote"]]`))
	}))
	defer srv.Close()

	orig := ytSuggestBaseURL
	ytSuggestBaseURL = srv.URL
	defer func() { ytSuggestBaseURL = orig }()

	got, err := SuggestYouTubeTopics(context.Background(), "oceano", "pt", []string{"Fossas Marianas"}, 10)
	if err != nil {
		t.Fatalf("erro inesperado: %v", err)
	}
	if len(got) != 2 {
		t.Fatalf("esperava 2 temas novos (sem o backlog), obteve %d: %+v", len(got), got)
	}
}
