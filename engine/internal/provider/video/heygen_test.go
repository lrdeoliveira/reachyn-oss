package video

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"os"
	"strings"
	"sync/atomic"
	"testing"
	"time"
)

type redirectTransport struct {
	target string
}

func (t redirectTransport) RoundTrip(req *http.Request) (*http.Response, error) {
	clone := req.Clone(req.Context())
	clone.URL.Scheme = "http"
	clone.URL.Host = t.target
	return http.DefaultTransport.RoundTrip(clone)
}

func TestHeygenVideoSubmitAndPoll(t *testing.T) {
	var polls atomic.Int32
	var apiKey atomic.Pointer[string]

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		k := r.Header.Get("X-Api-Key")
		apiKey.Store(&k)

		switch r.URL.Path {
		case "/v3/models/videos":
			if r.Method != http.MethodPost {
				http.Error(w, "bad method", http.StatusMethodNotAllowed)
				return
			}
			var body map[string]any
			if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
				http.Error(w, err.Error(), 400)
				return
			}
			if body["model"] != "heygen-video-1" {
				http.Error(w, "expected model heygen-video-1", 400)
				return
			}
			if body["mode"] != "image_to_video" {
				http.Error(w, "expected mode image_to_video", 400)
				return
			}
			w.WriteHeader(http.StatusAccepted)
			_ = json.NewEncoder(w).Encode(map[string]any{
				"data": map[string]any{
					"video_id": "test-vid-123",
					"status":   "pending",
				},
			})
		case "/v3/models/videos/test-vid-123":
			p := polls.Add(1)
			if p < 2 {
				_ = json.NewEncoder(w).Encode(map[string]any{
					"data": map[string]any{
						"status": "processing",
					},
				})
				return
			}
			_ = json.NewEncoder(w).Encode(map[string]any{
				"data": map[string]any{
					"status":    "completed",
					"video_url": "https://cdn.heygen.com/output/clip.mp4",
				},
			})
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()

	client := New("").WithHeygen("test-key-123")
	client.heygenHTTP.Transport = redirectTransport{target: srv.Listener.Addr().String()}

	url, err := client.HeygenVideo(t.Context(), "heygen-video-1", "a fox running in the forest", "9:16", "5", []string{"https://storage.example.com/img.jpg"})
	if err != nil {
		t.Fatalf("HeygenVideo falhou: %v", err)
	}

	if url != "https://cdn.heygen.com/output/clip.mp4" {
		t.Errorf("url esperada %q, veio %q", "https://cdn.heygen.com/output/clip.mp4", url)
	}

	if k := apiKey.Load(); k == nil || *k != "test-key-123" {
		t.Errorf("chave esperada %q, veio %v", "test-key-123", k)
	}
}

func TestHeygenLipSyncSubmitAndPoll(t *testing.T) {
	var polls atomic.Int32

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/v3/videos":
			if r.Method != http.MethodPost {
				http.Error(w, "bad method", http.StatusMethodNotAllowed)
				return
			}
			var body map[string]any
			if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
				http.Error(w, err.Error(), 400)
				return
			}
			if body["type"] != "image" {
				http.Error(w, "expected type image", 400)
				return
			}
			if body["audio_url"] != "https://storage.example.com/audio.mp3" {
				http.Error(w, "expected audio_url", 400)
				return
			}
			w.WriteHeader(http.StatusAccepted)
			_ = json.NewEncoder(w).Encode(map[string]any{
				"data": map[string]any{
					"video_id": "test-lip-456",
					"status":   "pending",
				},
			})
		case "/v3/videos/test-lip-456":
			p := polls.Add(1)
			if p < 2 {
				_ = json.NewEncoder(w).Encode(map[string]any{
					"data": map[string]any{
						"status": "processing",
					},
				})
				return
			}
			_ = json.NewEncoder(w).Encode(map[string]any{
				"data": map[string]any{
					"status":    "completed",
					"video_url": "https://cdn.heygen.com/output/lipsync.mp4",
				},
			})
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()

	client := New("").WithHeygen("test-key-123")
	client.heygenHTTP.Transport = redirectTransport{target: srv.Listener.Addr().String()}

	url, err := client.HeygenLipSync(t.Context(), "heygen-avatar", "https://storage.example.com/portrait.jpg", "https://storage.example.com/audio.mp3")
	if err != nil {
		t.Fatalf("HeygenLipSync falhou: %v", err)
	}

	if url != "https://cdn.heygen.com/output/lipsync.mp4" {
		t.Errorf("url esperada %q, veio %q", "https://cdn.heygen.com/output/lipsync.mp4", url)
	}
}

func TestHeygenPing(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/v3/users/me" {
			http.NotFound(w, r)
			return
		}
		if r.Header.Get("X-Api-Key") != "valid-key" {
			http.Error(w, "unauthorized", http.StatusUnauthorized)
			return
		}
		_ = json.NewEncoder(w).Encode(map[string]any{
			"data": map[string]any{
				"email": "test@example.com",
			},
		})
	}))
	defer srv.Close()

	client := New("").WithHeygen("valid-key")
	client.heygenHTTP.Transport = redirectTransport{target: srv.Listener.Addr().String()}

	if err := client.PingHeygen(t.Context()); err != nil {
		t.Fatalf("PingHeygen falhou com chave válida: %v", err)
	}

	clientBad := New("").WithHeygen("invalid-key")
	clientBad.heygenHTTP.Transport = redirectTransport{target: srv.Listener.Addr().String()}
	if err := clientBad.PingHeygen(t.Context()); err == nil {
		t.Fatalf("PingHeygen deveria ter falhado com chave inválida")
	}
}

func TestHeygenLivePing(t *testing.T) {
	key := os.Getenv("HEYGEN_LIVE_KEY")
	if key == "" {
		t.Skip("HEYGEN_LIVE_KEY não configurada")
	}
	client := New("").WithHeygen(key)
	ctx, cancel := context.WithTimeout(t.Context(), 10*time.Second)
	defer cancel()
	if err := client.PingHeygen(ctx); err != nil {
		t.Fatalf("PingHeygen live falhou: %v", err)
	}
}

func TestHeygenSemChave(t *testing.T) {
	client := New("").WithHeygen("")
	if client.HasHeygen() {
		t.Errorf("HasHeygen deveria ser falso sem chave")
	}
	if _, err := client.HeygenVideo(t.Context(), "heygen-video-1", "prompt", "9:16", "5", nil); err == nil {
		t.Errorf("esperado erro sem chave configurada")
	}
	if _, err := client.HeygenLipSync(t.Context(), "heygen-avatar", "img", "aud"); err == nil {
		t.Errorf("esperado erro sem chave configurada")
	}
}

func TestHeygenFalhaRetornaErro(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/v3/models/videos":
			_ = json.NewEncoder(w).Encode(map[string]any{
				"data": map[string]any{
					"video_id": "test-vid-fail",
					"status":   "pending",
				},
			})
		case "/v3/models/videos/test-vid-fail":
			_ = json.NewEncoder(w).Encode(map[string]any{
				"data": map[string]any{
					"status":          "failed",
					"failure_message": "Prompt rejected by safety filter",
				},
			})
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()

	client := New("").WithHeygen("key")
	client.heygenHTTP.Transport = redirectTransport{target: srv.Listener.Addr().String()}

	ctx, cancel := context.WithTimeout(t.Context(), 5*time.Second)
	defer cancel()

	_, err := client.HeygenVideo(ctx, "heygen-video-1", "unsafe prompt", "9:16", "5", nil)
	if err == nil {
		t.Fatalf("esperava erro de geração falha")
	}
	if !strings.Contains(err.Error(), "Prompt rejected by safety filter") {
		t.Errorf("erro deveria conter mensagem de falha, veio: %v", err)
	}
}
