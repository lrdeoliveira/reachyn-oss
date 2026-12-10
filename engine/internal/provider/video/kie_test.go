package video

import (
	"reflect"
	"testing"
)

// Specs reais do KieVideoSeeder (console) — o teste trava o contrato schema-driven: cada família da
// KIE quer o input num formato diferente (duration string vs int, refs array vs singular, model i2v
// separado). Um drift no seeder ou na montagem quebra aqui antes de ir pra prod.
func TestBuildKieVideoInput(t *testing.T) {
	seedance := KieVideoSpec{AspectField: "aspect_ratio", RefsField: "first_frame_url", RefsSingle: true, DurationField: "duration", DurationString: false}
	kling := KieVideoSpec{ModelI2V: "kling/v3-turbo-image-to-video", AspectField: "aspect_ratio", RefsField: "image_urls", RefsSingle: false, DurationField: "duration", DurationString: true, Extra: map[string]any{"resolution": "720p"}}
	// NoAspectI2V: o t2v do Wan EXIGE aspect_ratio, mas a variante i2v o REJEITA (422 "ratio is not
	// supported for image-to-video" — prod 2026-07-15). Daí o flag ser por-modelo, não "sempre i2v".
	wan := KieVideoSpec{ModelI2V: "wan/2-7-image-to-video", AspectField: "aspect_ratio", NoAspectI2V: true, RefsField: "first_frame_url", RefsSingle: true, DurationField: "duration", DurationString: false, Extra: map[string]any{"resolution": "720p"}}
	hailuo := KieVideoSpec{RefsField: "image_url", RefsSingle: true, DurationField: "duration", DurationString: true, Extra: map[string]any{"resolution": "768P"}}
	// Grok: duration é STRING na doc (docs.kie.ai/market/grok-imagine/image-to-video manda "6"), e o
	// aspect É aceito no i2v — ao contrário do Wan. Duas famílias, dois contratos: é por isso que o
	// spec é por-modelo e não uma regra global de "i2v faz assim".
	grok := KieVideoSpec{ModelI2V: "grok-imagine/image-to-video", AspectField: "aspect_ratio", RefsField: "image_urls", RefsSingle: false, DurationField: "duration", DurationString: true, Extra: map[string]any{"mode": "normal"}}

	cases := []struct {
		name      string
		model     string
		dur       string
		imgs      []string
		spec      KieVideoSpec
		wantModel string
		wantInput map[string]any
	}{
		{
			name:  "seedance t2v: duration INT, aspect, sem refs",
			model: "bytedance/seedance-2", dur: "6", imgs: nil, spec: seedance,
			wantModel: "bytedance/seedance-2",
			wantInput: map[string]any{"prompt": "p", "aspect_ratio": "9:16", "duration": 6},
		},
		{
			name:  "seedance i2v: first_frame_url STRING singular",
			model: "bytedance/seedance-2", dur: "10", imgs: []string{"u1"}, spec: seedance,
			wantModel: "bytedance/seedance-2",
			wantInput: map[string]any{"prompt": "p", "aspect_ratio": "9:16", "duration": 10, "first_frame_url": "u1"},
		},
		{
			name:  "kling t2v: duration STRING, resolution extra, model base",
			model: "kling/v3-turbo-text-to-video", dur: "6", imgs: nil, spec: kling,
			wantModel: "kling/v3-turbo-text-to-video",
			wantInput: map[string]any{"prompt": "p", "aspect_ratio": "9:16", "duration": "6", "resolution": "720p"},
		},
		{
			name:  "kling i2v: troca p/ model_i2v, refs ARRAY",
			model: "kling/v3-turbo-text-to-video", dur: "6", imgs: []string{"u1"}, spec: kling,
			wantModel: "kling/v3-turbo-image-to-video",
			wantInput: map[string]any{"prompt": "p", "aspect_ratio": "9:16", "duration": "6", "resolution": "720p", "image_urls": []string{"u1"}},
		},
		{
			// SEM aspect_ratio: mandá-lo aqui é o 422 que rodou em loop por 6h em prod (2026-07-15).
			name:  "wan i2v: troca model_i2v, SEM aspect (NoAspectI2V), duration INT, first_frame_url singular",
			model: "wan/2-7-text-to-video", dur: "6", imgs: []string{"u1"}, spec: wan,
			wantModel: "wan/2-7-image-to-video",
			wantInput: map[string]any{"prompt": "p", "duration": 6, "resolution": "720p", "first_frame_url": "u1"},
		},
		{
			// O MESMO spec no t2v mantém o aspect — o flag não pode vazar pro text-to-video.
			name:  "wan t2v: NoAspectI2V não afeta o t2v — aspect vai",
			model: "wan/2-7-text-to-video", dur: "6", imgs: nil, spec: wan,
			wantModel: "wan/2-7-text-to-video",
			wantInput: map[string]any{"prompt": "p", "aspect_ratio": "9:16", "duration": 6, "resolution": "720p"},
		},
		{
			name:  "hailuo i2v: sem aspect, duration STRING, image_url singular",
			model: "hailuo/2-3-image-to-video-pro", dur: "10", imgs: []string{"u1"}, spec: hailuo,
			wantModel: "hailuo/2-3-image-to-video-pro",
			wantInput: map[string]any{"prompt": "p", "duration": "10", "resolution": "768P", "image_url": "u1"},
		},
		{
			// Contraponto do Wan: MESMA forma (t2v/i2v separados + aspect), contrato OPOSTO no i2v —
			// aqui o aspect vai e a duration é string. Confirmado na doc oficial em 2026-07-15.
			name:  "grok i2v: aspect VAI (≠ Wan), duration STRING, image_urls ARRAY",
			model: "grok-imagine/text-to-video", dur: "6", imgs: []string{"u1"}, spec: grok,
			wantModel: "grok-imagine/image-to-video",
			wantInput: map[string]any{"prompt": "p", "aspect_ratio": "9:16", "duration": "6", "mode": "normal", "image_urls": []string{"u1"}},
		},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			gotModel, gotInput := buildKieVideoInput(c.model, "p", "9:16", c.dur, c.imgs, c.spec)
			if gotModel != c.wantModel {
				t.Errorf("model = %q, want %q", gotModel, c.wantModel)
			}
			if !reflect.DeepEqual(gotInput, c.wantInput) {
				t.Errorf("input =\n  %#v\nwant\n  %#v", gotInput, c.wantInput)
			}
		})
	}
}

// MULTI-REFERÊNCIA + teto do modelo (auditoria 2026-08-01): o console já cortava a lista em
// refsMax(), mas o engine mandava o que recebesse — e o `refs_max` do catálogo (capabilities.kie)
// chegava aqui e era DESCARTADO (o campo não existia no spec). Sem o teto, a 3ª referência do
// vid-economico volta 422 ("expected at most one last frame image content but got 2 instead"),
// retentada 3× por clipe, e a cena sai sem vídeo (caso real 2026-07-29).
func TestBuildKieVideoInputRefsMax(t *testing.T) {
	multi := KieVideoSpec{RefsField: "image_urls", RefsSingle: false}
	tres := []string{"u1", "u2", "u3"}

	t.Run("sem refs_max: manda tudo (comportamento histórico)", func(t *testing.T) {
		_, in := buildKieVideoInput("m", "p", "9:16", "", tres, multi)
		if !reflect.DeepEqual(in["image_urls"], tres) {
			t.Fatalf("image_urls = %#v, queria %#v", in["image_urls"], tres)
		}
	})
	t.Run("refs_max=2: corta a 3ª antes de virar 422", func(t *testing.T) {
		spec := multi
		spec.RefsMax = 2
		_, in := buildKieVideoInput("m", "p", "9:16", "", tres, spec)
		if !reflect.DeepEqual(in["image_urls"], []string{"u1", "u2"}) {
			t.Fatalf("image_urls = %#v, queria [u1 u2]", in["image_urls"])
		}
	})
	t.Run("refs_max maior que a lista não inventa refs", func(t *testing.T) {
		spec := multi
		spec.RefsMax = 5
		_, in := buildKieVideoInput("m", "p", "9:16", "", tres, spec)
		if !reflect.DeepEqual(in["image_urls"], tres) {
			t.Fatalf("image_urls = %#v, queria %#v", in["image_urls"], tres)
		}
	})
	// Modelo de UMA imagem: usa a 1ª e NÃO falha, mesmo recebendo várias.
	t.Run("refs_single: várias refs → só a 1ª, sem erro", func(t *testing.T) {
		_, in := buildKieVideoInput("m", "p", "9:16", "", tres, KieVideoSpec{RefsField: "image_url", RefsSingle: true})
		if in["image_url"] != "u1" {
			t.Fatalf("image_url = %#v, queria u1", in["image_url"])
		}
	})
}
