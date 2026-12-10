package music

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestCliMusicPeloMmx(t *testing.T) {
	var got map[string]any
	var token string
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/v1/generate-music" {
			http.NotFound(w, r)
			return
		}
		token = r.Header.Get("X-Bridge-Token")
		_ = json.NewDecoder(r.Body).Decode(&got)
		_ = json.NewEncoder(w).Encode(map[string]any{"ok": true, "b64": base64.StdEncoding.EncodeToString([]byte("ID3fake")), "ext": "mp3"})
	}))
	defer srv.Close()

	c := New("", "")
	if c.PeloMmx() {
		t.Fatal("sem bridge não pode dizer que vai pelo mmx")
	}
	c.WithCliBridge(srv.URL, "tok")
	data, ext, err := c.CliMusic(context.Background(), "music-2.6-free", "lofi", "", true)
	if err != nil || string(data) != "ID3fake" || ext != "mp3" {
		t.Fatalf("data=%q ext=%q err=%v", data, ext, err)
	}
	if token != "tok" || got["provider"] != "mmx-music" || got["instrumental"] != true || got["model"] != "music-2.6-free" {
		t.Fatalf("payload/token errado: %v token=%q", got, token)
	}

	// Modelo fora da lista da CLI não vai (cai no default do mmx).
	got = nil
	if _, _, err := c.CliMusic(context.Background(), "yue2", "lofi", "", true); err != nil {
		t.Fatal(err)
	}
	if _, tem := got["model"]; tem {
		t.Fatalf("modelo fora da allowlist foi enviado: %v", got["model"])
	}
}

func TestCliMusicErroDoBridge(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusBadRequest)
		_ = json.NewEncoder(w).Encode(map[string]any{"error": "descreva a música"})
	}))
	defer srv.Close()
	_, _, err := New("", "").WithCliBridge(srv.URL, "t").CliMusic(context.Background(), "", "", "", false)
	if err == nil || err.Error() != "cli-bridge música: descreva a música" {
		t.Fatalf("erro = %v", err)
	}
}
