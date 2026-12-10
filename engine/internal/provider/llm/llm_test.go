package llm

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestGoogleChat(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("x-goog-api-key") != "test-key" {
			t.Errorf("expected api key test-key, got %s", r.Header.Get("x-goog-api-key"))
		}
		if r.URL.Path != "/models/gemini-3.8-flash:generateContent" {
			t.Errorf("expected /models/gemini-3.8-flash:generateContent, got %s", r.URL.Path)
		}
		var req map[string]any
		if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
			t.Fatalf("json decode err: %v", err)
		}
		w.Header().Set("Content-Type", "application/json")
		_ = json.NewEncoder(w).Encode(map[string]any{
			"candidates": []map[string]any{
				{
					"content": map[string]any{
						"parts": []map[string]string{
							{"text": "Olá do Gemini"},
						},
						"role": "model",
					},
					"finishReason": "STOP",
				},
			},
		})
	}))
	defer srv.Close()

	c := New("", "", LLMConfig{}).WithGoogle("test-key", srv.URL, "gemini-3.8-flash")
	if !c.HasGoogle() {
		t.Fatal("expected HasGoogle to be true")
	}

	out, err := c.GoogleChat(context.Background(), "gemini-3.8-flash", "sistema", "usuario", 1024, false)
	if err != nil {
		t.Fatalf("GoogleChat failed: %v", err)
	}
	if out != "Olá do Gemini" {
		t.Fatalf("unexpected out: %s", out)
	}
}

func TestPingGoogle(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("x-goog-api-key") != "test-key" {
			w.WriteHeader(http.StatusUnauthorized)
			return
		}
		if r.URL.Path != "/models/gemini-3.8-flash" {
			w.WriteHeader(http.StatusNotFound)
			return
		}
		w.WriteHeader(http.StatusOK)
		_, _ = w.Write([]byte(`{"name":"models/gemini-3.8-flash"}`))
	}))
	defer srv.Close()

	c := New("", "", LLMConfig{}).WithGoogle("test-key", srv.URL, "gemini-3.8-flash")
	if err := c.PingGoogle(context.Background()); err != nil {
		t.Fatalf("PingGoogle failed: %v", err)
	}
}
