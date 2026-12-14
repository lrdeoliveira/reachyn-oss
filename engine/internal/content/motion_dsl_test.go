package content

import (
	"bytes"
	"math"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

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
		{"vidro: Seu conteúdo no piloto | Do roteiro ao post", "card_vidro_3d", 0, ""},
		{"globo: São Paulo > Lisboa, Lisboa > Londres", "card_globo_3d", 2, ""},
		{"globo: Rio, Paris, Dubai", "card_globo_3d", 3, ""},
		{"grafico3d: Jan 12, Fev 30, Mar 45", "card_grafico_3d", 3, ""},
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
	for _, bad := range []string{"", "sem_dois_pontos", "desconhecido: a, b", "compara: so_um_lado", "linha: unico",
		"globo: Lisboa", "globo: Rio > , Paris > Roma", "globo: A>B, B>C, C>D, D>E, E>F", "grafico3d: Jan, Fev", "grafico3d: só 1"} {
		if _, err := ParseMotionDSL(bad, "", "9:16", 4, nil); err == nil {
			t.Fatalf("esperava erro para DSL inválida %q", bad)
		}
	}
}

func TestParseMotionDSL_GloboSoComCidadesDaLista(t *testing.T) {
	if _, err := ParseMotionDSL("globo: SP > Cape Town, Floripa > New York", "", "9:16", 5, nil); err != nil {
		t.Fatalf("apelidos e nomes em inglês deveriam valer: %v", err)
	}
	if _, err := ParseMotionDSL("globo: São Luís > Foz do Iguaçu", "", "9:16", 5, nil); err != nil {
		t.Fatalf("acento deveria ser ignorado: %v", err)
	}
	_, err := ParseMotionDSL("globo: Lisboa > Atlântida", "", "9:16", 5, nil)
	if err == nil || !strings.Contains(err.Error(), `"Atlântida"`) {
		t.Fatalf("cidade desconhecida deveria ser recusada pelo nome, veio %v", err)
	}
}

// A lista do motor é cópia da do renderer: divergência faria o roteiro aprovar uma cidade que o
// render recusa (ou o contrário).
func TestCidadesDoGlobo_IgualAoRenderer(t *testing.T) {
	doRenderer, err := os.ReadFile(filepath.Join("..", "..", "..", "media", "motion-renderer", "cidades.json"))
	if err != nil {
		t.Skip("renderer fora deste checkout")
	}
	if !bytes.Equal(doRenderer, cidadesGloboJSON) {
		t.Fatal("engine/internal/content/cidades_globo.json difere de media/motion-renderer/cidades.json: copie o do renderer")
	}
}

func TestCardsDoRoteiro_LimpaETeto(t *testing.T) {
	beats := func(dsls ...string) []Beat {
		out := make([]Beat, len(dsls))
		for i, d := range dsls {
			out[i] = Beat{Caption: "c", Script: "s", ImagePrompt: "p", MotionDSL: d}
		}
		return out
	}
	// 6 cenas: teto 1. O inválido e o modelo antigo (linha) caem; vale o primeiro card bom.
	got := cardsDoRoteiro(beats("linha: A, B", "grafico3d: Jan, Fev", "grafico3d: 2023 12, 2024 30", "vidro: Tese | x", "", ""), "", "9:16")
	var com []int
	for i, b := range got {
		if b.MotionDSL != "" {
			com = append(com, i)
		}
	}
	if len(com) != 1 || com[0] != 2 {
		t.Fatalf("esperava só a cena 3 com card, veio %v", com)
	}
	// Vox nunca tem card; peça curta também não.
	for _, b := range cardsDoRoteiro(beats("vidro: A | B", "", "", "", ""), VoxPreset, "9:16") {
		if b.MotionDSL != "" {
			t.Fatal("Vox não pode ter card")
		}
	}
	if cardsDoRoteiro(beats("vidro: A | B", ""), "", "9:16")[0].MotionDSL != "" {
		t.Fatal("peça de 2 cenas não pode ter card")
	}
	// Globo com cidade fora da lista cai.
	if cardsDoRoteiro(beats("globo: Lisboa > Atlântida", "", "", ""), "", "9:16")[0].MotionDSL != "" {
		t.Fatal("globo com cidade desconhecida deveria cair")
	}
	if tetoDeCards(12) != 3 || tetoDeCards(7) != 1 || tetoDeCards(2) != 0 {
		t.Fatal("teto de cards errado")
	}
}

// Mesmas regras do numeroDaBarra do renderer (revisão de 2026-12-13).
func TestNumeroDaBarra(t *testing.T) {
	casos := map[string]float64{
		"2021 182": 182, "Loja 1.234,56": 1234.56, "1,234.56": 1234.56, "Site 1.200": 1200, "3,5x Vendas": 3.5,
		"App 1k": 1000, "2,5 mil": 2500, "1,5 bi": 1.5e9, "+120% Alcance": 120,
	}
	for in, want := range casos {
		if got, ok := numeroDaBarra(in); !ok || math.Abs(got-want) > 1e-9 {
			t.Errorf("%q: veio %v (ok=%v), esperava %v", in, got, ok, want)
		}
	}
	if _, ok := numeroDaBarra("A 1.2.3,4,5"); ok {
		t.Error("número malformado deveria ser recusado")
	}
	spec, err := ParseMotionDSL("grafico3d: Loja 1.234,56, Site 2,5 mil, App 3k", "", "9:16", 5, nil)
	if err != nil || len(spec.Items) != 3 || spec.Items[1] != "Site 2,5 mil" {
		t.Errorf("vírgula decimal não pode separar barras: %v %q", err, spec.Items)
	}
	// Negativo vale (a barra desce do eixo zero); todas em zero, não.
	if _, err := ParseMotionDSL("grafico3d: Lucro 300, Prejuízo -200", "", "9:16", 5, nil); err != nil {
		t.Fatalf("negativo deveria valer: %v", err)
	}
	if _, err := ParseMotionDSL("grafico3d: A 0, B 0", "", "9:16", 5, nil); err == nil {
		t.Fatal("todas as barras em zero deveriam ser recusadas")
	}
	if _, err := ParseMotionDSL("grafico3d: A 1.2.3,4.5, B 2", "", "9:16", 5, nil); err == nil {
		t.Error("gráfico com número malformado deveria ser recusado")
	}
}
