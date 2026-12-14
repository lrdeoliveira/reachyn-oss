package music

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"mime/multipart"
	"net/http"
	"net/http/httptest"
	"net/textproto"
	"strings"
	"testing"
)

func multipartEleven(t *testing.T, audio []byte, palavras []map[string]any) (string, []byte) {
	t.Helper()
	var buf bytes.Buffer
	mw := multipart.NewWriter(&buf)
	h := textproto.MIMEHeader{"Content-Type": {"application/json"}}
	pw, _ := mw.CreatePart(h)
	j, _ := json.Marshal(map[string]any{"composition_plan": map[string]any{}, "song_metadata": map[string]any{}, "words_timestamps": palavras})
	_, _ = pw.Write(j)
	h = textproto.MIMEHeader{"Content-Type": {"audio/mpeg"}, "Content-Disposition": {`attachment; filename="music.mp3"`}}
	pw, _ = mw.CreatePart(h)
	_, _ = pw.Write(audio)
	_ = mw.Close()
	return "multipart/mixed; boundary=" + mw.Boundary(), buf.Bytes()
}

func servidorEleven(t *testing.T, pedido *map[string]any, chave *string) (*Client, func()) {
	t.Helper()
	ct, corpo := multipartEleven(t, []byte("ID3-fake"), []map[string]any{
		{"word": "Você", "start_ms": 600, "end_ms": 840}, {"word": "sabia", "start_ms": 900, "end_ms": 1440},
	})
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/v1/music/detailed" {
			t.Errorf("caminho errado: %s", r.URL.Path)
		}
		*chave = r.Header.Get("xi-api-key")
		b, _ := io.ReadAll(r.Body)
		_ = json.Unmarshal(b, pedido)
		w.Header().Set("Content-Type", ct)
		_, _ = w.Write(corpo)
	}))
	c := New("", "").WithElevenLabs("chave-teste")
	c.elevenBase = srv.URL
	return c, srv.Close
}

const letraComMarcador = "[Verse]\nVocê sabia que o mel não estraga?\nGuardado no pote, o tempo não apaga\n\n[Chorus]\nMel, mel, mel\nDoce como o céu"

func TestElevenMusicComLetraMandaChunksEParseiaOMultipart(t *testing.T) {
	var pedido map[string]any
	var chave string
	c, fecha := servidorEleven(t, &pedido, &chave)
	defer fecha()

	f, err := c.ElevenMusic(context.Background(), "pop brasileiro, violão", letraComMarcador, false, 30)
	if err != nil {
		t.Fatal(err)
	}
	if string(f.Audio) != "ID3-fake" || len(f.Palavras) != 2 {
		t.Fatalf("resultado errado: %q %v", f.Audio, f.Palavras)
	}
	if f.Palavras[1].Word != "sabia" || f.Palavras[1].Start != 0.9 || f.Palavras[1].End != 1.44 {
		t.Fatalf("palavra errada: %+v", f.Palavras[1])
	}
	if chave != "chave-teste" || pedido["model_id"] != "music_v2_5" || pedido["with_timestamps"] != true {
		t.Fatalf("pedido errado: %v / %q", pedido, chave)
	}
	if _, tem := pedido["prompt"]; tem {
		t.Fatal("com letra não pode mandar prompt junto do plano")
	}
	chunks := pedido["composition_plan"].(map[string]any)["chunks"].([]any)
	if len(chunks) != 2 {
		t.Fatalf("esperava 2 trechos, veio %d", len(chunks))
	}
	c0 := chunks[0].(map[string]any)
	if !strings.HasPrefix(c0["text"].(string), "[Verse]\nVocê sabia") {
		t.Fatalf("o marcador some do texto: %q", c0["text"])
	}
	total := 0.0
	for _, x := range chunks {
		total += x.(map[string]any)["duration_ms"].(float64)
	}
	if total != 30000 {
		t.Fatalf("a duração total deveria ser 30000 ms, veio %v", total)
	}
	if ps := c0["positive_styles"].([]any); len(ps) != 2 || ps[0] != "pop brasileiro" {
		t.Fatalf("estilos errados: %v", ps)
	}
}

func TestElevenMusicSemLetraUsaSoOPrompt(t *testing.T) {
	var pedido map[string]any
	var chave string
	c, fecha := servidorEleven(t, &pedido, &chave)
	defer fecha()
	if _, err := c.ElevenMusic(context.Background(), "lo-fi calmo", "", true, 45); err != nil {
		t.Fatal(err)
	}
	if pedido["prompt"] != "lo-fi calmo" || pedido["force_instrumental"] != true || pedido["music_length_ms"] != float64(45000) {
		t.Fatalf("pedido sem letra errado: %v", pedido)
	}
	if _, tem := pedido["composition_plan"]; tem {
		t.Fatal("sem letra não manda plano")
	}
}

func TestElevenPlanoSemMarcadorDivideEmBlocosDeQuatroLinhas(t *testing.T) {
	var ls []string
	for i := 0; i < 9; i++ {
		ls = append(ls, "linha de teste número um")
	}
	ch, err := ElevenPlano("pop", strings.Join(ls, "\n"), 0)
	if err != nil {
		t.Fatal(err)
	}
	// 9 linhas: 4 + 5 (a sobra de 1 linha fica no bloco anterior? aqui 9 = 4 + 4 + 1 → 4 + 5).
	if len(ch) != 2 || strings.Count(ch[0].Text, "\n") != 3 || strings.Count(ch[1].Text, "\n") != 4 {
		t.Fatalf("blocos errados: %+v", ch)
	}
	for _, x := range ch {
		if x.DurationMs < 3000 || x.DurationMs > 120000 {
			t.Fatalf("duração fora do limite: %d", x.DurationMs)
		}
	}
}

func TestElevenPlanoDistribuiPorSilabasEPassaDe120s(t *testing.T) {
	curta, longa := "[A]\nsim", "[B]\n"+strings.Repeat("palavra comprida demais para cantar\n", 6)
	ch, err := ElevenPlano("pop", curta+"\n"+longa, 60)
	if err != nil {
		t.Fatal(err)
	}
	if ch[0].DurationMs >= ch[1].DurationMs || ch[0].DurationMs+ch[1].DurationMs != 60000 {
		t.Fatalf("a seção maior deveria ganhar mais tempo: %d / %d", ch[0].DurationMs, ch[1].DurationMs)
	}
	// Letra enorme sem duração pedida: não cabe em 120 s.
	if _, err := ElevenPlano("pop", strings.Repeat("uma linha bem comprida de letra para estourar o tempo\n", 80), 0); err == nil {
		t.Fatal("deveria recusar letra que não cabe em 120 s")
	}
	// Com duração pedida acima do teto: limita em 120 s.
	ch, err = ElevenPlano("pop", curta, 300)
	if err != nil || ch[0].DurationMs != 120000 {
		t.Fatalf("deveria limitar em 120 s: %v %+v", err, ch)
	}
}

// Erro do fornecedor não vaza o nome nem o corpo.
func TestElevenMusicErroSemNomeDoFornecedor(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusUnprocessableEntity)
		_, _ = w.Write([]byte(`{"detail":{"message":"ElevenLabs invalid api key"}}`))
	}))
	defer srv.Close()
	c := New("", "").WithElevenLabs("x")
	c.elevenBase = srv.URL
	_, err := c.ElevenMusic(context.Background(), "x", "", false, 0)
	if err == nil || strings.Contains(strings.ToLower(err.Error()), "eleven") {
		t.Fatalf("erro deveria existir e não citar o fornecedor: %v", err)
	}
}

func TestElevenMultipartSemAudioEhErro(t *testing.T) {
	ct, corpo := multipartEleven(t, nil, nil)
	if _, err := lerMultipartEleven(ct, bytes.NewReader(corpo)); err == nil {
		t.Fatal("sem áudio deveria falhar")
	}
	if _, err := lerMultipartEleven("application/json", strings.NewReader("{}")); err == nil {
		t.Fatal("resposta que não é multipart deveria falhar")
	}
}

func TestEhEleven(t *testing.T) {
	if !EhEleven("music_v2_5") || EhEleven("lyria-3-pro-preview") || EhEleven("") || EhEleven("comfy:yue2") {
		t.Fatal("EhEleven errado")
	}
}
