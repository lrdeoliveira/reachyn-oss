package content

import (
	"context"
	"testing"

	"github.com/redfoxcode/reachyn/engine/internal/identity"
)

// O veredito do juiz só reprova com resposta clara. Texto solto em volta do JSON é tolerado;
// resposta ilegível NÃO reprova (fiscal confuso não pode gastar refações nem travar a entrega).
func TestLerVereditoSexo(t *testing.T) {
	casos := []struct {
		resp string
		quer bool
		nome string
	}{
		{`{"oposto_visivel": true, "motivo": "sheath visible"}`, true, "reprova"},
		{"```json\n{\"oposto_visivel\": false, \"motivo\": \"belly hidden\"}\n```", false, "aprova com cerca"},
		{`Sure! {"oposto_visivel": true, "motivo": "x"} hope it helps`, true, "json no meio do texto"},
		{`não sei dizer`, false, "ilegível não reprova"},
		{``, false, "vazio não reprova"},
	}
	for _, c := range casos {
		if got, _ := lerVereditoSexo(c.resp); got != c.quer {
			t.Errorf("%s: veio %v, queria %v", c.nome, got, c.quer)
		}
	}
}

// O sexo viaja pelo contexto só quando é um valor reconhecido; lixo não liga a trava.
func TestSexoNoContexto(t *testing.T) {
	for in, quer := range map[string]string{"female": "female", " Fêmea ": "female", "F": "female", "male": "male", "macho": "male", "": "", "talvez": ""} {
		if got := identity.SexoTravado(identity.ComSexo(context.Background(), in)); got != quer {
			t.Errorf("%q → %q, queria %q", in, got, quer)
		}
	}
	if identity.ReforcoDeSexo("female") == "" || identity.ReforcoDeSexo("") != "" {
		t.Error("reforço de sexo: fêmea precisa de frase, sem trava não")
	}
}
