package content

import (
	"testing"
	"time"
)

// O carrossel dá 200 s a cada etapa de texto: a primária fica com 120 s e a reserva com 80 s.
// Antes a primária podia gastar os 200 s e a reserva nascia com o prazo vencido (draft 476).
func TestFatiaDaReserva(t *testing.T) {
	casos := []struct {
		resta, quer time.Duration
	}{
		{200 * time.Second, 80 * time.Second},
		{600 * time.Second, 90 * time.Second}, // teto de 90 s
		{60 * time.Second, 24 * time.Second},
		{40 * time.Second, 0}, // a primária ficaria com menos de 30 s: não divide
		{0, 0},
	}
	for _, c := range casos {
		if got := fatiaDaReserva(c.resta); got != c.quer {
			t.Errorf("fatiaDaReserva(%v) = %v, quer %v", c.resta, got, c.quer)
		}
	}
}
