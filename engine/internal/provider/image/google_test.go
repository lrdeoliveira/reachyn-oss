package image

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestGoogleImage_Success(t *testing.T) {
	fakeImageBytes := []byte("fake-png-content-data")
	encoded := base64.StdEncoding.EncodeToString(fakeImageBytes)

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get(googleAuthHeader) != "teste-chave-google" {
			http.Error(w, "unauthorized", http.StatusUnauthorized)
			return
		}
		if !strings.Contains(r.URL.Path, ":generateContent") {
			http.Error(w, "not found", http.StatusNotFound)
			return
		}

		var reqBody map[string]any
		_ = json.NewDecoder(r.Body).Decode(&reqBody)

		w.Header().Set("Content-Type", "application/json")
		resp := map[string]any{
			"candidates": []map[string]any{
				{
					"content": map[string]any{
						"parts": []map[string]any{
							{
								"inlineData": map[string]any{
									"mimeType": "image/png",
									"data":     encoded,
								},
							},
						},
					},
				},
			},
		}
		_ = json.NewEncoder(w).Encode(resp)
	}))
	defer srv.Close()

	c := New("").WithGoogle("teste-chave-google")
	c.http = srv.Client()
	c.http.Transport = redireciona{srv.URL}

	data, ext, err := c.GoogleImage(context.Background(), "gemini-2.5-flash-image", "a cat in a garden", "16:9", "realista", nil)
	if err != nil {
		t.Fatalf("GoogleImage falhou: %v", err)
	}

	if ext != "png" {
		t.Errorf("extesperada 'png', obteve %q", ext)
	}

	if string(data) != string(fakeImageBytes) {
		t.Errorf("conteúdo da imagem difere: obteve %q, queria %q", string(data), string(fakeImageBytes))
	}
}

func TestGoogleImage_SemChave(t *testing.T) {
	c := New("")
	_, _, err := c.GoogleImage(context.Background(), "gemini-2.5-flash-image", "prompt", "1:1", "", nil)
	if err == nil {
		t.Fatal("esperava erro sem chave configurada")
	}
}
