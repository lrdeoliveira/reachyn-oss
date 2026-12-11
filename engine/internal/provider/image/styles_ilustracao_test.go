package image

import (
	"strings"
	"testing"
)

// Os formatos Boneco 2D, Quadro Branco e Linha Minimalista usam a técnica "ilustracao": sem ela no
// mapa, a técnica caía em "realista" e o boneco saía como foto (2026-12-11).
func TestIlustracaoNaoCaiEmRealista(t *testing.T) {
	pre, suf := StyleParts("ilustracao")
	if strings.Contains(pre, "Photorealistic") || !strings.Contains(pre, "2D illustration") || suf == Styles["realista"] {
		t.Fatalf("ilustracao caiu no realista: %q / %q", pre, suf)
	}
}
