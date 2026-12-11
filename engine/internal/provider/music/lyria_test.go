package music

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

// O Lyria devolve texto e áudio em partes, sem ordem garantida: tem de achar o áudio.
func TestLyriaMusicAchaOAudioEntreAsPartes(t *testing.T) {
	mp3 := []byte("ID3-fake-mp3")
	var pedido map[string]any
	var caminho, chave string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		caminho, chave = r.URL.Path, r.Header.Get("x-goog-api-key")
		b, _ := io.ReadAll(r.Body)
		_ = json.Unmarshal(b, &pedido)
		_ = json.NewEncoder(w).Encode(map[string]any{"candidates": []any{map[string]any{"content": map[string]any{"parts": []any{
			map[string]any{"text": "[[A0]] [[B1]]"},
			map[string]any{"inlineData": map[string]any{"mimeType": "audio/mpeg", "data": base64.StdEncoding.EncodeToString(mp3)}},
		}}}}})
	}))
	defer srv.Close()
	c := New("", "").WithGoogle("chave-teste")
	c.googleBase = srv.URL

	got, err := c.LyriaMusic(context.Background(), "", "lo-fi calmo", "", true, 30)
	if err != nil {
		t.Fatal(err)
	}
	if string(got) != string(mp3) {
		t.Fatalf("áudio errado: %q", got)
	}
	if caminho != "/models/"+LyriaPadrao+":generateContent" || chave != "chave-teste" {
		t.Fatalf("pedido errado: %s / %q", caminho, chave)
	}
	texto, _ := json.Marshal(pedido)
	if !strings.Contains(string(texto), "Instrumental only, no vocals") || !strings.Contains(string(texto), "about 30 seconds") {
		t.Fatalf("o pedido não leva instrumental e duração: %s", texto)
	}
}

// Erro do fornecedor não pode vazar o nome dele nem o corpo da resposta.
func TestLyriaMusicErroSemNomeDoFornecedor(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusForbidden)
		_, _ = w.Write([]byte(`{"error":{"message":"Google API key not valid"}}`))
	}))
	defer srv.Close()
	c := New("", "").WithGoogle("x")
	c.googleBase = srv.URL

	_, err := c.LyriaMusic(context.Background(), "lyria-3.5", "x", "", false, 0)
	if err == nil || strings.Contains(strings.ToLower(err.Error()), "google") {
		t.Fatalf("erro deveria existir e não citar o fornecedor: %v", err)
	}
}

func TestLyriaPedidoComLetra(t *testing.T) {
	p := LyriaPedido("samba alegre", "[Verse] olá", false, 0)
	if !strings.Contains(p, "Lyrics:\n[Verse] olá") || strings.Contains(p, "Instrumental") {
		t.Fatalf("pedido com letra errado: %q", p)
	}
}
