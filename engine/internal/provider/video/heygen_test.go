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

func newTestHeygenClient(srvURL string) *Client {
	c := New("").WithHeygen("test-key-v3").WithHeygenBase(srvURL)
	c.heygenPollInterval = 5 * time.Millisecond
	return c
}

func TestHeygenListAvatars(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("X-Api-Key") != "test-key-v3" {
			http.Error(w, "unauthorized HeyGen key", http.StatusUnauthorized)
			return
		}
		if r.Method != http.MethodGet || r.URL.Path != "/v3/avatars/looks" {
			http.NotFound(w, r)
			return
		}
		if r.URL.Query().Get("limit") != "25" {
			http.Error(w, "bad limit", http.StatusBadRequest)
			return
		}
		_ = json.NewEncoder(w).Encode(map[string]any{
			"data": []map[string]any{
				{
					"id":                    "look-1",
					"name":                  "Ana",
					"gender":                "female",
					"looks_count":           3,
					"default_voice_id":      "voice-1",
					"preview_image_url":     "https://cdn.example/ana.jpg",
					"preview_video_url":     "https://cdn.example/ana.mp4",
					"supported_api_engines": []string{"avatar_v", "heygen-avatar-6-turbo"},
				},
			},
		})
	}))
	defer srv.Close()

	c := newTestHeygenClient(srv.URL)
	avatars, err := c.HeygenListAvatars(t.Context(), 25)
	if err != nil {
		t.Fatalf("HeygenListAvatars falhou: %v", err)
	}
	if len(avatars) != 1 {
		t.Fatalf("esperava 1 avatar, veio %d", len(avatars))
	}
	if avatars[0].ID != "look-1" || avatars[0].Name != "Ana" || avatars[0].LooksCount != 3 || avatars[0].DefaultVoiceID != "voice-1" {
		t.Errorf("avatar inesperado: %+v", avatars[0])
	}
	if len(avatars[0].SupportedAPIEngines) != 2 || avatars[0].SupportedAPIEngines[0] != "avatar_v" || avatars[0].SupportedAPIEngines[1] != "heygen-avatar-6-turbo" {
		t.Errorf("supported_api_engines inesperado: %+v", avatars[0].SupportedAPIEngines)
	}

	// Erro HTTP e checagem white-label
	bad := New("").WithHeygen("wrong-key").WithHeygenBase(srv.URL)
	_, err = bad.HeygenListAvatars(t.Context(), 10)
	if err == nil {
		t.Fatalf("esperava erro HTTP")
	}
	if strings.Contains(strings.ToLower(err.Error()), "heygen") {
		t.Errorf("erro vazou nome do provedor: %v", err)
	}
}

func TestHeygenListVoices(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("X-Api-Key") != "test-key-v3" {
			http.Error(w, "HeyGen forbidden", http.StatusForbidden)
			return
		}
		if r.Method != http.MethodGet || r.URL.Path != "/v3/voices" {
			http.NotFound(w, r)
			return
		}
		if r.URL.Query().Get("limit") != "30" {
			http.Error(w, "bad limit", http.StatusBadRequest)
			return
		}
		_ = json.NewEncoder(w).Encode(map[string]any{
			"data": []map[string]any{
				{
					"voice_id":          "v-br-1",
					"name":              "Lucas",
					"language":          "Portuguese",
					"gender":            "male",
					"preview_audio_url": "https://cdn.example/lucas.mp3",
				},
			},
		})
	}))
	defer srv.Close()

	c := newTestHeygenClient(srv.URL)
	voices, err := c.HeygenListVoices(t.Context(), 30)
	if err != nil {
		t.Fatalf("HeygenListVoices falhou: %v", err)
	}
	if len(voices) != 1 {
		t.Fatalf("esperava 1 voz, veio %d", len(voices))
	}
	if voices[0].VoiceID != "v-br-1" || voices[0].Language != "Portuguese" || voices[0].PreviewAudioURL != "https://cdn.example/lucas.mp3" {
		t.Errorf("voz inesperada: %+v", voices[0])
	}

	bad := New("").WithHeygen("wrong").WithHeygenBase(srv.URL)
	_, err = bad.HeygenListVoices(t.Context(), 10)
	if err == nil {
		t.Fatalf("esperava erro HTTP")
	}
	if strings.Contains(strings.ToLower(err.Error()), "heygen") {
		t.Errorf("erro vazou nome do provedor: %v", err)
	}
}

func TestHeygenTranslationLanguages(t *testing.T) {
	var failNext atomic.Bool
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if failNext.Load() {
			http.Error(w, "HeyGen internal error", http.StatusInternalServerError)
			return
		}
		if r.Method != http.MethodGet || r.URL.Path != "/v3/video-translations/languages" {
			http.NotFound(w, r)
			return
		}
		_ = json.NewEncoder(w).Encode(map[string]any{
			"data": map[string]any{
				"available_on_current_plan": []string{"Portuguese", "English", "Spanish"},
			},
		})
	}))
	defer srv.Close()

	c := newTestHeygenClient(srv.URL)
	langs, err := c.HeygenTranslationLanguages(t.Context())
	if err != nil {
		t.Fatalf("HeygenTranslationLanguages falhou: %v", err)
	}
	if len(langs) != 3 || langs[0] != "Portuguese" || langs[2] != "Spanish" {
		t.Errorf("idiomas inesperados: %v", langs)
	}

	failNext.Store(true)
	_, err = c.HeygenTranslationLanguages(t.Context())
	if err == nil {
		t.Fatalf("esperava erro HTTP 500")
	}
	if strings.Contains(strings.ToLower(err.Error()), "heygen") {
		t.Errorf("erro vazou nome do provedor: %v", err)
	}
}

func TestHeygenGenerateAvatarAndEngineV3(t *testing.T) {
	var polls atomic.Int32
	var captured map[string]any

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/v3/videos":
			if r.Method != http.MethodPost {
				http.Error(w, "bad method", http.StatusMethodNotAllowed)
				return
			}
			var body map[string]any
			if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
				http.Error(w, err.Error(), http.StatusBadRequest)
				return
			}
			captured = body
			w.WriteHeader(http.StatusAccepted)
			_ = json.NewEncoder(w).Encode(map[string]any{
				"data": map[string]any{"video_id": "av-vid-1"},
			})
		case "/v3/videos/av-vid-1":
			if polls.Add(1) < 2 {
				_ = json.NewEncoder(w).Encode(map[string]any{
					"data": map[string]any{"status": "processing"},
				})
				return
			}
			_ = json.NewEncoder(w).Encode(map[string]any{
				"data": map[string]any{
					"status":    "completed",
					"video_url": "https://cdn.example/avatar-out.mp4",
				},
			})
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()

	c := newTestHeygenClient(srv.URL)
	outURL, err := c.HeygenGenerateAvatar(t.Context(), HeygenAvatarReq{
		Mode:         "avatar",
		AvatarID:     "av-123",
		Script:       "Olá mundo!",
		VoiceID:      "voice-br",
		Engine:       "heygen-avatar-6-turbo",
		Resolution:   "2k",
		MotionPrompt: "gesticulando com entusiasmo",
	})
	if err != nil {
		t.Fatalf("HeygenGenerateAvatar (avatar) falhou: %v", err)
	}
	if outURL != "https://cdn.example/avatar-out.mp4" {
		t.Errorf("url inesperada: %q", outURL)
	}
	if captured["type"] != "avatar" || captured["avatar_id"] != "av-123" {
		t.Errorf("payload avatar incorreto: %v", captured)
	}
	if captured["script"] != "Olá mundo!" || captured["voice_id"] != "voice-br" {
		t.Errorf("payload script/voice incorreto: %v", captured)
	}
	eng, ok := captured["engine"].(map[string]any)
	if !ok || eng["type"] != "heygen-avatar-6-turbo" {
		t.Errorf("engine.type esperado heygen-avatar-6-turbo, veio: %v", captured["engine"])
	}
	if captured["resolution"] != "2k" || captured["motion_prompt"] != "gesticulando com entusiasmo" {
		t.Errorf("resolution/motion_prompt incorreto: %v", captured)
	}

	// Modo image + audioUrl
	polls.Store(0)
	captured = nil
	outURL, err = c.HeygenGenerateAvatar(t.Context(), HeygenAvatarReq{
		Mode:     "image",
		ImageURL: "https://storage.example/photo.jpg",
		AudioURL: "https://storage.example/fala.mp3",
		Engine:   "avatar_iv",
	})
	if err != nil {
		t.Fatalf("HeygenGenerateAvatar (image) falhou: %v", err)
	}
	if outURL != "https://cdn.example/avatar-out.mp4" {
		t.Errorf("url inesperada: %q", outURL)
	}
	if captured["type"] != "image" || captured["audio_url"] != "https://storage.example/fala.mp3" {
		t.Errorf("payload image incorreto: %v", captured)
	}
	imgObj, ok := captured["image"].(map[string]any)
	if !ok || imgObj["type"] != "url" || imgObj["url"] != "https://storage.example/photo.jpg" {
		t.Errorf("objeto image incorreto: %v", captured["image"])
	}
	if _, hasScript := captured["script"]; hasScript {
		t.Errorf("não deveria enviar script quando audio_url está presente")
	}

	// HeygenLipSync com engine v3 (heygen-avatar-6-turbo)
	polls.Store(0)
	captured = nil
	outURL, err = c.HeygenLipSync(t.Context(), "heygen-avatar-6-turbo", "https://storage.example/p.jpg", "https://storage.example/a.mp3")
	if err != nil {
		t.Fatalf("HeygenLipSync v3 falhou: %v", err)
	}
	if outURL != "https://cdn.example/avatar-out.mp4" {
		t.Errorf("url inesperada: %q", outURL)
	}
	eng, ok = captured["engine"].(map[string]any)
	if !ok || eng["type"] != "heygen-avatar-6-turbo" {
		t.Errorf("HeygenLipSync deveria enviar engine.type=heygen-avatar-6-turbo, veio: %v", captured["engine"])
	}
}

func TestHeygenTranslateVideo(t *testing.T) {
	var polls atomic.Int32
	var captured map[string]any
	var returnHTTP500 atomic.Bool

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if returnHTTP500.Load() {
			http.Error(w, "HeyGen upstream error", http.StatusBadGateway)
			return
		}
		switch r.URL.Path {
		case "/v3/video-translations":
			if r.Method != http.MethodPost {
				http.Error(w, "bad method", http.StatusMethodNotAllowed)
				return
			}
			var body map[string]any
			if err := json.NewDecoder(r.Body).Decode(&body); err != nil {
				http.Error(w, err.Error(), http.StatusBadRequest)
				return
			}
			captured = body
			w.WriteHeader(http.StatusAccepted)
			_ = json.NewEncoder(w).Encode(map[string]any{
				"data": map[string]any{
					"video_translation_ids": []string{"tr-999"},
				},
			})
		case "/v3/video-translations/tr-999":
			if polls.Add(1) < 2 {
				_ = json.NewEncoder(w).Encode(map[string]any{
					"data": map[string]any{"status": "running"},
				})
				return
			}
			_ = json.NewEncoder(w).Encode(map[string]any{
				"data": map[string]any{
					"status":          "success",
					"url":             "https://cdn.example/dubbed.mp4",
					"srt_caption_url": "https://cdn.example/dubbed.srt",
					"vtt_caption_url": "https://cdn.example/dubbed.vtt",
				},
			})
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()

	c := newTestHeygenClient(srv.URL)
	res, err := c.HeygenTranslateVideo(t.Context(), HeygenTranslateReq{
		VideoURL:       "https://storage.example/orig.mp4",
		OutputLanguage: "English",
		Title:          "Demo EN",
	})
	if err != nil {
		t.Fatalf("HeygenTranslateVideo falhou: %v", err)
	}
	if res.VideoURL != "https://cdn.example/dubbed.mp4" || res.SrtURL != "https://cdn.example/dubbed.srt" || res.VttURL != "https://cdn.example/dubbed.vtt" {
		t.Errorf("resultado inesperado: %+v", res)
	}
	if captured["mode"] != "speed" {
		t.Errorf("mode default esperado speed, veio %v", captured["mode"])
	}
	if captured["title"] != "Demo EN" {
		t.Errorf("title esperado Demo EN, veio %v", captured["title"])
	}
	vidObj, ok := captured["video"].(map[string]any)
	if !ok || vidObj["type"] != "url" || vidObj["url"] != "https://storage.example/orig.mp4" {
		t.Errorf("objeto video incorreto: %v", captured["video"])
	}

	// Erro HTTP e checagem white-label
	returnHTTP500.Store(true)
	_, err = c.HeygenTranslateVideo(t.Context(), HeygenTranslateReq{
		VideoURL:       "https://storage.example/orig.mp4",
		OutputLanguage: "English",
	})
	if err == nil {
		t.Fatalf("esperava erro HTTP")
	}
	if strings.Contains(strings.ToLower(err.Error()), "heygen") {
		t.Errorf("erro vazou nome do provedor: %v", err)
	}
}

// Video 1: duração inteira 5..30, imagem em `image:{type,url}` e avatar sem foto = erro (2026-12-11).
func TestHeygenVideoBodyContrato(t *testing.T) {
	b := heygenVideoBody("um farol", "9:16", "10", "")
	if b["mode"] != "text_to_video" || b["duration"] != 10 || b["resolution"] != "768p" {
		t.Fatalf("t2v errado: %#v", b)
	}
	if _, tem := b["image"]; tem {
		t.Fatal("t2v não leva imagem")
	}
	b = heygenVideoBody("um farol", "9:16", "", "https://x/a.png")
	img, _ := b["image"].(map[string]any)
	if b["mode"] != "image_to_video" || img["type"] != "url" || img["url"] != "https://x/a.png" || b["duration"] != 5 {
		t.Fatalf("i2v errado: %#v", b)
	}
	for in, want := range map[string]int{"3": 5, "8.4": 8, "45": 30, "abc": 5, "6s": 6} {
		if got := heygenDuracao(in); got != want {
			t.Fatalf("heygenDuracao(%q)=%d, quer %d", in, got, want)
		}
	}
}

func TestHeygenAvatarSemFotoNaoViraVideo1(t *testing.T) {
	chamou := false
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { chamou = true }))
	defer srv.Close()
	c := New("").WithHeygen("k")
	c.heygenBase = srv.URL
	if _, err := c.HeygenVideo(context.Background(), "heygen-avatar-6-turbo", "oi", "9:16", "5", nil); err == nil {
		t.Fatal("avatar sem foto devia falhar")
	}
	if chamou {
		t.Fatal("não podia chamar o provedor")
	}
}
