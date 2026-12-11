package content

import "testing"

func TestParseMotionDSL_TodosOsTiposCore(t *testing.T) {
	cases := []struct {
		dsl      string
		wantTpl  string
		wantLen  int
		wantCore string
	}{
		{"linha: Entrada, Processo, Saída", "card_fluxo", 3, ""},
		{"orbita: Roteiro, Voz, Arte @ REACHYN", "card_orbital", 3, "REACHYN"},
		{"escada: Ideia, Rascunho, Publicado", "card_escada", 3, ""},
		{"compara: Manual (4h) | Reachyn (3 min)", "card_comparacao", 2, ""},
		{"metricas: +120% Retenção, 0 GPU, 4s Render", "card_metricas", 3, ""},
		{"capa: O Fim do Custo de GPU | Estilo Vox Programático", "card_capa", 0, ""},
		{"quadro: Como Funciona | Roteiro, Voz, Render", "card_whiteboard", 3, ""},
		{"minimal: Menos ruído, mais retenção | Linha minimalista", "card_minimal", 0, ""},
	}

	for _, tc := range cases {
		spec, err := ParseMotionDSL(tc.dsl, "Título Base", "16:9", 5.0, nil)
		if err != nil {
			t.Fatalf("DSL %q falhou: %v", tc.dsl, err)
		}
		if spec.Template != tc.wantTpl {
			t.Fatalf("DSL %q: esperava template %q, obteve %q", tc.dsl, tc.wantTpl, spec.Template)
		}
		if len(spec.Items) != tc.wantLen {
			t.Fatalf("DSL %q: esperava %d itens, obteve %d", tc.dsl, tc.wantLen, len(spec.Items))
		}
		if tc.wantCore != "" && spec.Core != tc.wantCore {
			t.Fatalf("DSL %q: esperava core %q, obteve %q", tc.dsl, tc.wantCore, spec.Core)
		}
	}
}

func TestParseMotionDSL_RejeitaInvalido(t *testing.T) {
	for _, bad := range []string{"", "sem_dois_pontos", "desconhecido: a, b", "compara: so_um_lado", "linha: unico"} {
		if _, err := ParseMotionDSL(bad, "", "9:16", 4, nil); err == nil {
			t.Fatalf("esperava erro para DSL inválida %q", bad)
		}
	}
}
