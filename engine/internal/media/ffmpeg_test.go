package media

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"sync/atomic"
	"testing"
	"time"
)

// Legenda ANIMADA no FILME (auditoria 2026-08-01): o console mandava `subtitleAnim`/
// `subtitleAccentColor` no /v1/filmassemble (mesmo subtitleStyleFrom das Histórias/Mídia) e o
// engine nem lia os campos — escolher pop/karaoke/bounce no Filme não fazia nada. Este teste
// trava as DUAS pontas: o preset chega ao ffmpeg-service quando escolhido, e o body fica
// EXATAMENTE como era (sem as chaves novas) quando não vem preset.
func capturaConcat(t *testing.T, o FilmMixOpts) map[string]any {
	t.Helper()
	var got map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		if err := json.Unmarshal(raw, &got); err != nil {
			t.Errorf("body inválido: %v", err)
		}
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"video_url":"http://x/f.mp4"}`))
	}))
	defer srv.Close()
	if _, err := New(srv.URL, "tok").ConcatClips(context.Background(), []string{"c1.mp4"}, o); err != nil {
		t.Fatalf("ConcatClips: %v", err)
	}
	return got
}

func TestConcatClipsLegendaAnimada(t *testing.T) {
	body := capturaConcat(t, FilmMixOpts{
		Subtitles: true,
		Sub:       SubtitleStyle{Anim: "karaoke", AccentColor: "#FF00AA"},
	})
	if body["subtitle_anim"] != "karaoke" {
		t.Errorf("subtitle_anim = %#v, queria karaoke", body["subtitle_anim"])
	}
	if body["subtitle_accent_color"] != "#FF00AA" {
		t.Errorf("subtitle_accent_color = %#v, queria #FF00AA", body["subtitle_accent_color"])
	}
}

// Sem preset animado o payload não ganha campo nenhum — o Filme de hoje sai byte a byte igual.
func TestConcatClipsSemAnimNaoMudaOBody(t *testing.T) {
	body := capturaConcat(t, FilmMixOpts{Subtitles: true, Sub: SubtitleStyle{Pos: "top"}})
	for _, k := range []string{"subtitle_anim", "subtitle_accent_color"} {
		if _, ok := body[k]; ok {
			t.Errorf("%s não deveria estar no body sem preset animado", k)
		}
	}
	if body["subtitle_pos"] != "top" {
		t.Errorf("subtitle_pos = %#v, queria top (estilo de sempre intacto)", body["subtitle_pos"])
	}
}

// 🎵🖼️ Faixa pronta + capa (2026-12-10): chegam ao serviço quando informadas e não aparecem
// quando não — o body antigo segue idêntico. cover_first_frames só vai quando escolhido
// (ausente = o serviço decide pelo formato: ligada no vertical).
func TestConcatClipsCapaEFaixa(t *testing.T) {
	nao := false
	body := capturaConcat(t, FilmMixOpts{CoverMusic: CoverMusicOpts{
		MusicURL: "https://media.x/m.mp3", CoverURL: "https://media.x/c.jpg", CoverFirstFrames: &nao,
	}})
	if body["music_url"] != "https://media.x/m.mp3" || body["cover_url"] != "https://media.x/c.jpg" {
		t.Errorf("music_url/cover_url não chegaram: %#v / %#v", body["music_url"], body["cover_url"])
	}
	if body["cover_first_frames"] != false {
		t.Errorf("cover_first_frames = %#v, queria false", body["cover_first_frames"])
	}
	vazio := capturaConcat(t, FilmMixOpts{})
	for _, k := range []string{"music_url", "cover_url", "cover_first_frames"} {
		if _, ok := vazio[k]; ok {
			t.Errorf("%s não deveria estar no body sem a opção", k)
		}
	}
}

func TestShortformCapaEFaixa(t *testing.T) {
	var got map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		_ = json.Unmarshal(raw, &got)
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"video_url":"http://x/s.mp4"}`))
	}))
	defer srv.Close()
	fin := FinishOpts{CoverMusic: CoverMusicOpts{CoverURL: "https://media.x/c.jpg"}}
	if _, err := New(srv.URL, "tok").Shortform(context.Background(), []ShortBeat{{ClipURL: "c.mp4"}}, "v", true, true, true, "", false, "pt-BR", "9:16", SubtitleStyle{}, NarrationOpts{}, fin, TransitionOpts{}); err != nil {
		t.Fatalf("Shortform: %v", err)
	}
	if got["cover_url"] != "https://media.x/c.jpg" {
		t.Errorf("cover_url = %#v", got["cover_url"])
	}
	if _, ok := got["cover_first_frames"]; ok {
		t.Error("cover_first_frames não deveria ir sem escolha (o serviço decide pelo formato)")
	}
}

// NormalizeImage: troca pela URL normalizada quando o serviço responde, e devolve a original
// em qualquer falha (o envio ao motor nunca morre por causa da normalização).
func TestNormalizeImage(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/normalize-image" {
			t.Errorf("rota inesperada: %s", r.URL.Path)
		}
		var in map[string]string
		_ = json.NewDecoder(r.Body).Decode(&in)
		if in["url"] == "https://x/quebra.png" {
			w.WriteHeader(http.StatusInternalServerError)
			_, _ = w.Write([]byte(`{"error":"falhou"}`))
			return
		}
		_, _ = w.Write([]byte(`{"url":"https://s3/novo.png","changed":true}`))
	}))
	defer srv.Close()
	c := New(srv.URL, "")

	if got := c.NormalizeImage(context.Background(), "https://x/webp-disfarcado.png"); got != "https://s3/novo.png" {
		t.Fatalf("esperava a URL normalizada, veio %q", got)
	}
	if got := c.NormalizeImage(context.Background(), "https://x/quebra.png"); got != "https://x/quebra.png" {
		t.Fatalf("falha deve devolver a original, veio %q", got)
	}
	if got := c.NormalizeImage(context.Background(), ""); got != "" {
		t.Fatalf("vazio deve continuar vazio, veio %q", got)
	}
}

func TestPersistDurable_RetentaEFalhaSemDevolverOrigem(t *testing.T) {
	persistBackoff = []time.Duration{time.Millisecond, time.Millisecond}
	var n atomic.Int32
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if n.Add(1) < 3 {
			w.WriteHeader(500)
			_, _ = w.Write([]byte(`{"error":"x"}`))
			return
		}
		_, _ = w.Write([]byte(`{"url":"https://s3.example.com/a.mp4"}`))
	}))
	defer srv.Close()
	c := New(srv.URL, "")
	u, err := c.PersistDurable(context.Background(), "https://prov.example/a.mp4", "video", "mp4")
	if err != nil || u != "https://s3.example.com/a.mp4" || n.Load() != 3 {
		t.Fatalf("u=%q err=%v tentativas=%d", u, err, n.Load())
	}

	bad := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { w.WriteHeader(500) }))
	defer bad.Close()
	u, err = New(bad.URL, "").PersistDurable(context.Background(), "https://prov.example/a.mp4", "video", "mp4")
	if err == nil || u != "" {
		t.Fatalf("deveria falhar sem devolver a URL efêmera: u=%q err=%v", u, err)
	}
}

// Capa com a paleta do canal: as cores só vão quando vêm; sem elas o corpo fica como antes.
func TestThumbnailMandaCoresSoQuandoVem(t *testing.T) {
	var corpos []map[string]any
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		raw, _ := io.ReadAll(r.Body)
		var got map[string]any
		_ = json.Unmarshal(raw, &got)
		corpos = append(corpos, got)
		w.Header().Set("Content-Type", "application/json")
		_, _ = w.Write([]byte(`{"url":"http://x/t.jpg"}`))
	}))
	defer srv.Close()
	c := New(srv.URL, "tok")
	if _, err := c.Thumbnail(context.Background(), "v.mp4", "Título", map[string]string{"texto": "#FFFFFF"}); err != nil {
		t.Fatalf("Thumbnail: %v", err)
	}
	if _, err := c.Thumbnail(context.Background(), "v.mp4", "Título", nil); err != nil {
		t.Fatalf("Thumbnail sem cores: %v", err)
	}
	if cores, ok := corpos[0]["cores"].(map[string]any); !ok || cores["texto"] != "#FFFFFF" {
		t.Fatalf("cores não foram: %v", corpos[0])
	}
	if _, tem := corpos[1]["cores"]; tem {
		t.Fatalf("sem cores não deveria mandar o campo: %v", corpos[1])
	}
}
