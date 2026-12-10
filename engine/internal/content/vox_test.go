package content

import (
	"context"
	"fmt"
	"testing"
	"time"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

// O quadro do Storyboard não nasce de prompt vazio: erro claro ANTES de qualquer chamada ao motor.
func TestGenerateVoxImagePromptVazio(t *testing.T) {
	s := &Service{}
	if _, err := s.GenerateVoxImage(context.Background(), "   ", "9:16", ""); err == nil {
		t.Fatal("esperava erro para image_prompt vazio")
	}
}

// Sem quadro aprovado E sem prompt não há o que animar.
func TestGenerateVoxSceneSemQuadroNemPrompt(t *testing.T) {
	s := &Service{}
	if _, err := s.GenerateVoxScene(context.Background(), "", VideoOptions{}); err == nil {
		t.Fatal("esperava erro: cena sem image_prompt e sem image_url")
	}
}

// A cena aprovada entra na montagem com a MESMA regra do filme completo: com a 2ª arte vira
// clipe (1ª metade da frase) + arte (2ª metade); sem ela, um segmento com a frase inteira.
func TestVoxSegmentosParidadeComFilmeCompleto(t *testing.T) {
	b := Beat{Caption: "c", Script: "O preço subiu demais, e ninguém percebeu a tempo.", Sfx: "paper slide"}
	dois := voxSegmentos(VoxPreset, "clip.mp4", "b.png", b)
	if len(dois) != 2 || dois[0].ClipURL != "clip.mp4" || dois[1].ImageURL != "b.png" {
		t.Fatalf("esperava clipe + 2ª arte, veio %+v", dois)
	}
	if dois[0].Script == b.Script || dois[1].Script == "" || dois[0].ShotSecs != 0 {
		t.Fatalf("a frase devia ser partida e o clipe sem recorte interno: %+v", dois)
	}
	um := voxSegmentos(VoxPreset, "clip.mp4", "", b)
	if len(um) != 1 || um[0].Script != b.Script || um[0].SfxGain == 0 {
		t.Fatalf("sem 2ª arte devia ser um segmento com a frase inteira: %+v", um)
	}
}

// Pedido pago já aceito pelo provedor não pode ser reenviado (pagaria duas vezes); erro
// permanente (contrato, saldo) também não melhora com outra tentativa.
func TestRetryNaoRepeteJaCobradoNemErroPermanente(t *testing.T) {
	for nome, e := range map[string]error{
		"aceito": gerr.Accepted(fmt.Errorf("poll expirou")),
		"config": gerr.Configf("modelo inválido"),
		"quota":  gerr.Quotaf("sem saldo"),
	} {
		n := 0
		_, err := retry(context.Background(), 3, time.Millisecond, func() (string, error) { n++; return "", e })
		if err == nil || n != 1 {
			t.Fatalf("%s: esperava 1 tentativa, foram %d", nome, n)
		}
	}
	n := 0
	_, _ = retry(context.Background(), 3, time.Millisecond, func() (string, error) { n++; return "", fmt.Errorf("oscilou") })
	if n != 3 {
		t.Fatalf("erro transitório devia tentar 3 vezes, foram %d", n)
	}
}
