package media

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"testing"
)

// 🗣️ Voz do canal (2026-12-10): o texto FALADO (say + say_map) e a velocidade por formato chegam
// ao serviço de mídia; beat sem troca não ganha campo nenhum (montagem de sempre, byte a byte).
func capturaShort(t *testing.T, beats []ShortBeat, nar NarrationOpts) map[string]any {
	t.Helper()
	var got map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		if err := json.Unmarshal(raw, &got); err != nil {
			t.Errorf("body inválido: %v", err)
		}
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"video_url":"http://x/s.mp4"}`))
	}))
	defer srv.Close()
	if _, err := New(srv.URL, "tok").Shortform(context.Background(), beats, "v", true, true, false, "", false, "pt-BR", "9:16", SubtitleStyle{}, nar, FinishOpts{}, TransitionOpts{}); err != nil {
		t.Fatalf("Shortform: %v", err)
	}
	return got
}

func TestShortformLevaTextoFaladoEVelocidade(t *testing.T) {
	body := capturaShort(t, []ShortBeat{
		{ImageURL: "i.png", Script: "Custa R$ 50.", Say: "Custa cinquenta reais.", SayMap: [][2]string{{"Custa", "Custa"}, {"R$ 50.", "cinquenta reais."}}},
		{ImageURL: "j.png", Script: "Sem troca aqui."},
	}, NarrationOpts{Speed: 1.15})
	if body["tts_speed"] != 1.15 {
		t.Errorf("tts_speed = %#v, queria 1.15", body["tts_speed"])
	}
	beats := body["beats"].([]any)
	b0 := beats[0].(map[string]any)
	if b0["say"] != "Custa cinquenta reais." || b0["script"] != "Custa R$ 50." {
		t.Errorf("beat 0 = %#v: a voz recebe o falado e a legenda o script", b0)
	}
	if m := b0["say_map"].([]any); len(m) != 2 || m[1].([]any)[0] != "R$ 50." {
		t.Errorf("say_map = %#v", b0["say_map"])
	}
	b1 := beats[1].(map[string]any)
	for _, k := range []string{"say", "say_map"} {
		if _, ok := b1[k]; ok {
			t.Errorf("beat sem troca não deveria levar %s", k)
		}
	}
}
