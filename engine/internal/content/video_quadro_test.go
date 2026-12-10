package content

import (
	"testing"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
	"github.com/redfoxcode/reachyn/engine/internal/media"
	"github.com/redfoxcode/reachyn/engine/internal/provider/video"
)

// Vídeo padrão (GPU pequena) pedido só por texto precisa de imagem de partida. Sem gerador de imagem
// configurado, o pedido vira erro de config claro (o console estorna), nunca um panic.
func TestQuadroInicialSemGeradorDeImagemEhConfig(t *testing.T) {
	s := New(nil, nil, nil, nil, nil, video.New(""), nil, nil, media.New("", ""), nil, nil)
	_, err := s.quadroInicialNoFormato(t.Context(), "uma raposa", "9:16")
	if gerr.KindOf(err) != gerr.Config {
		t.Fatalf("sem gerador de imagem deveria ser erro de config, veio: %v", err)
	}
}
