package speech

import "testing"

func TestFiltrarVozesPorIdioma(t *testing.T) {
	todas := []Voice{
		{ID: "pt1", Language: "pt", Accent: "brazilian"},
		{ID: "en1", Language: "en", Accent: "american"},
		{ID: "en2", Accent: "british"},
		{ID: "es1", Language: "es", Accent: "mexican"},
	}
	ids := func(v []Voice) (out []string) {
		for _, x := range v {
			out = append(out, x.ID)
		}
		return
	}
	cases := map[string][]string{
		"":      {"pt1"},
		"pt-BR": {"pt1"},
		"en-US": {"en1", "en2"},
		"all":   {"pt1", "en1", "en2", "es1"},
	}
	for lang, want := range cases {
		got := ids(filtrarVozes(todas, lang))
		if len(got) != len(want) {
			t.Fatalf("lang %q: got %v want %v", lang, got, want)
		}
		for i := range want {
			if got[i] != want[i] {
				t.Fatalf("lang %q: got %v want %v", lang, got, want)
			}
		}
	}
	// Sem nenhuma voz do idioma, devolve todas (nunca vazio).
	if got := filtrarVozes([]Voice{{ID: "es1", Language: "es"}}, "en-US"); len(got) != 1 {
		t.Fatalf("fallback: %v", got)
	}
}
