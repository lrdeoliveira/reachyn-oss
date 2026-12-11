package speech

import (
	"context"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
)

func TestHeygenTTSPedidoEDownload(t *testing.T) {
	var corpo map[string]any
	var srv *httptest.Server
	srv = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		switch r.URL.Path {
		case "/v3/models/audio/tts":
			if r.Header.Get("X-Api-Key") != "k" {
				t.Errorf("sem chave")
			}
			_ = json.NewDecoder(r.Body).Decode(&corpo)
			_, _ = w.Write([]byte(`{"audio_url":"` + srv.URL + `/a.mp3","duration":1.2}`))
		case "/a.mp3":
			_, _ = w.Write([]byte("MP3"))
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()

	c := New("").WithHeygen("k").withHeygenBase(srv.URL)
	data, ext, err := c.HeygenTTS(context.Background(), "heygen-voice-1-turbo", "Olá", "voz1", "pt-BR")
	if err != nil || string(data) != "MP3" || ext != "mp3" {
		t.Fatalf("data=%q ext=%q err=%v", data, ext, err)
	}
	if corpo["model"] != "heygen-voice-1-turbo" || corpo["voice_id"] != "voz1" || corpo["language"] != "pt" {
		t.Fatalf("corpo errado: %#v", corpo)
	}
	if of, _ := corpo["output_format"].(map[string]any); of["encoding"] != "mp3" {
		t.Fatalf("sem mp3: %#v", corpo["output_format"])
	}
}

func TestHeygenTTSErrosSemNomeDoProvedor(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		http.Error(w, `{"error":"bad voice"}`, http.StatusBadRequest)
	}))
	defer srv.Close()
	casos := []struct {
		c            *Client
		model, voice string
	}{
		{New(""), "heygen-voice-1", "v"},                                         // sem chave
		{New("").WithHeygen("k"), "heygen-voice-1-turbo-free", "v"},              // modelo fora da lista
		{New("").WithHeygen("k"), "heygen-voice-1", ""},                          // sem voz
		{New("").WithHeygen("k").withHeygenBase(srv.URL), "heygen-voice-1", "v"}, // 400 do provedor
	}
	for i, k := range casos {
		_, _, err := k.c.HeygenTTS(context.Background(), k.model, "oi", k.voice, "en-US")
		if err == nil {
			t.Fatalf("caso %d devia falhar", i)
		}
		if strings.Contains(strings.ToLower(err.Error()), "heygen") {
			t.Fatalf("caso %d cita o provedor: %v", i, err)
		}
	}
	if !IsHeygenSpeech(" HeyGen-Voice-1 ") || IsHeygenSpeech("eleven_v3") {
		t.Fatal("IsHeygenSpeech errado")
	}
}
