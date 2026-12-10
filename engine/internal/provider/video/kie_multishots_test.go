package video

import (
	"reflect"
	"strings"
	"testing"
)

// TestDistributeShotDurations — trava o contrato do modo multi_shots da doc oficial: cada corte
// leva duration 1-12s, prompt ≤500 chars, e a soma das durações = total pedido (o resto vai pros
// ÚLTIMOS cortes). Sem isso a duração de topo divergia da soma dos cortes (input inconsistente).
func TestDistributeShotDurations(t *testing.T) {
	cases := []struct {
		name    string
		prompts []string
		total   int
		wantDur []int
	}{
		{"divisão exata", []string{"a", "b", "c"}, 9, []int{3, 3, 3}},
		{"resto vai pros últimos", []string{"a", "b", "c"}, 10, []int{3, 3, 4}},
		{"resto 2 nos dois últimos", []string{"a", "b", "c", "d"}, 14, []int{3, 3, 4, 4}},
		{"máximo do modo (15s/5)", []string{"a", "b", "c", "d", "e"}, 15, []int{3, 3, 3, 3, 3}},
		{"2 cortes no teto", []string{"a", "b"}, 15, []int{7, 8}},
		{"total menor que nº de cortes → 1s cada", []string{"a", "b", "c"}, 2, []int{1, 1, 1}},
		{"nenhum prompt → nil", nil, 10, nil},
	}
	for _, c := range cases {
		t.Run(c.name, func(t *testing.T) {
			got := DistributeShotDurations(c.prompts, c.total)
			if c.wantDur == nil {
				if got != nil {
					t.Fatalf("quero nil, veio %v", got)
				}
				return
			}
			if len(got) != len(c.wantDur) {
				t.Fatalf("len = %d; quero %d", len(got), len(c.wantDur))
			}
			for i, sh := range got {
				if sh.Duration != c.wantDur[i] {
					t.Errorf("shot %d duration = %d; quero %d", i, sh.Duration, c.wantDur[i])
				}
				if sh.Duration < 1 || sh.Duration > 12 {
					t.Errorf("shot %d duration = %d fora do range documentado 1-12", i, sh.Duration)
				}
			}
		})
	}
}

// Prompt de corte é clampado a 500 runas (limite documentado por corte) sem quebrar UTF-8.
func TestDistributeShotDurationsClampsPrompt(t *testing.T) {
	long := strings.Repeat("ação", 200) // 800 runas, multibyte
	got := DistributeShotDurations([]string{long, "b"}, 10)
	if n := len([]rune(got[0].Prompt)); n != 500 {
		t.Errorf("prompt clampado a %d runas; quero 500", n)
	}
	// não pode cortar caractere UTF-8 no meio (string continua válida)
	if !strings.HasPrefix(long, got[0].Prompt) {
		t.Error("prompt clampado não é prefixo do original (corte de rune quebrado)")
	}
}

// TestBuildKieMultiShotsInput — trava o CONTRATO REAL do multi_shots (doc oficial da KIE,
// conferida 2026-07-04): multi_shots:true obrigatório (sem ele o multi_prompt é ignorado),
// cada corte {prompt,duration}, cap 5 cortes, duração de topo = SOMA dos cortes (string no
// Kling), refs em array, aspecto no campo do spec, extras mesclados.
func TestBuildKieMultiShotsInput(t *testing.T) {
	kling := KieVideoSpec{
		AspectField: "aspect_ratio", RefsField: "image_urls", RefsSingle: false,
		DurationField: "duration", DurationString: true,
		Extra:            map[string]any{"mode": "pro", "sound": false},
		MultiPromptField: "multi_prompt",
	}
	shots := []MultiShot{{Prompt: "corte um", Duration: 5}, {Prompt: "corte dois", Duration: 5}}

	got := buildKieMultiShotsInput(shots, "16:9", "https://s3/img.jpg", kling)
	want := map[string]any{
		"prompt":      "corte um", // topo = 1º corte (a KIE ignora com multi_shots:true, mas nunca vazio)
		"multi_shots": true,
		"multi_prompt": []map[string]any{
			{"prompt": "corte um", "duration": 5},
			{"prompt": "corte dois", "duration": 5},
		},
		"aspect_ratio": "16:9",
		"duration":     "10", // soma dos cortes, STRING (Kling)
		"mode":         "pro",
		"sound":        false,
		"image_urls":   []string{"https://s3/img.jpg"},
	}
	if !reflect.DeepEqual(got, want) {
		t.Errorf("input divergente:\n got: %#v\nwant: %#v", got, want)
	}
}

// REGRESSÃO (achado no teste funcional 2026-07-04): o catálogo do Kling embute
// `multi_shots:false` e `multi_prompt:[]` no Extra (defaults do modo normal). Se o Extra for
// aplicado DEPOIS dos campos do modo multi, ele DESLIGA o modo (multi_shots vira false) e a KIE
// gera um vídeo normal de 1 prompt — silenciosamente errado. Este teste trava a ordem correta.
func TestBuildKieMultiShotsInputExtraNaoDesligaModo(t *testing.T) {
	// Espelha o spec REAL de prod: extra com multi_shots:false + multi_prompt:[] embutidos.
	spec := KieVideoSpec{
		AspectField: "aspect_ratio", RefsField: "image_urls", RefsSingle: false,
		DurationField: "duration", DurationString: false,
		Extra:            map[string]any{"mode": "pro", "sound": false, "multi_shots": false, "multi_prompt": []any{}},
		MultiPromptField: "multi_prompt",
	}
	shots := []MultiShot{{Prompt: "a", Duration: 3}, {Prompt: "b", Duration: 3}}
	got := buildKieMultiShotsInput(shots, "16:9", "u", spec)

	if got["multi_shots"] != true {
		t.Fatalf("multi_shots = %v; o Extra do catálogo NÃO pode desligar o modo (quero true)", got["multi_shots"])
	}
	multi, ok := got["multi_prompt"].([]map[string]any)
	if !ok || len(multi) != 2 {
		t.Fatalf("multi_prompt = %#v; o Extra vazio NÃO pode apagar os cortes (quero 2)", got["multi_prompt"])
	}
	if got["mode"] != "pro" { // os OUTROS campos do Extra continuam valendo
		t.Errorf("mode = %v; quero pro (Extra legítimo preservado)", got["mode"])
	}
}

// Acima de 5 cortes o input corta em 5 (limite "até 5 shots" da doc) e a soma acompanha.
func TestBuildKieMultiShotsInputCapsAtFive(t *testing.T) {
	spec := KieVideoSpec{MultiPromptField: "multi_prompt", DurationField: "duration", DurationString: true}
	shots := make([]MultiShot, 7)
	for i := range shots {
		shots[i] = MultiShot{Prompt: "s", Duration: 2}
	}
	got := buildKieMultiShotsInput(shots, "", "", spec)
	multi := got["multi_prompt"].([]map[string]any)
	if len(multi) != 5 {
		t.Errorf("cortes = %d; quero 5 (cap documentado)", len(multi))
	}
	if got["duration"] != "10" {
		t.Errorf("duração de topo = %v; quero \"10\" (soma dos 5 cortes que FICARAM)", got["duration"])
	}
}

// Erros de validação do KieVideoMultiShots retornam ANTES de qualquer I/O — testáveis com um
// client zero-value (sem chave) e um com chave (sem rede: os guards falham primeiro).
func TestKieVideoMultiShotsValidation(t *testing.T) {
	okSpec := KieVideoSpec{MultiPromptField: "multi_prompt"}
	twoShots := []MultiShot{{Prompt: "a", Duration: 3}, {Prompt: "b", Duration: 3}}
	c := &Client{kieKey: "k"}

	if _, err := (&Client{}).KieVideoMultiShots(t.Context(), "m", twoShots, "", "", okSpec); err == nil {
		t.Error("sem chave: quero erro")
	}
	if _, err := c.KieVideoMultiShots(t.Context(), "", twoShots, "", "", okSpec); err == nil {
		t.Error("sem model: quero erro")
	}
	if _, err := c.KieVideoMultiShots(t.Context(), "m", twoShots, "", "", KieVideoSpec{}); err == nil {
		t.Error("spec sem multi_prompt_field: quero erro")
	}
	if _, err := c.KieVideoMultiShots(t.Context(), "m", twoShots[:1], "", "", okSpec); err == nil {
		t.Error("1 corte só: quero erro (mínimo 2)")
	}
}
