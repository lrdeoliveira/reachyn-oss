package api

import (
	"errors"
	"testing"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

func TestMotivoDaMalha(t *testing.T) {
	casos := []struct {
		nome string
		nos  []string
		err  error
		quer string
	}{
		{"pronto", []string{"Trellis"}, nil, ""},
		{"servidor sem o no", nil, nil, "sem_gerador"},
		{"sem configuracao", nil, gerr.Configf("malha 3D: motor local não configurado (COMFY_URL)"), "config"},
		{"fora do ar", nil, errors.New("dial tcp: connection refused"), "falha"},
	}
	for _, c := range casos {
		if got := motivoDaMalha(c.nos, c.err); got != c.quer {
			t.Errorf("%s: motivo %q, queria %q", c.nome, got, c.quer)
		}
	}
}
