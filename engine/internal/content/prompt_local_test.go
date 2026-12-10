package content

import (
	"strings"
	"testing"
)

func TestExpandeNoLocal(t *testing.T) {
	casos := map[string]bool{
		"zimage-t2i":                                   true,
		"zimage-hires":                                 true,
		"zimage-composicao":                            true,
		"sdxl-t2i@sd_xl_base_1.0.safetensors":          true,
		"sd15-t2i@DreamShaper_8_pruned.safetensors":    true,
		"qwen21-t2i":                                   true,
		"sd15-t2i@fantassified_icons_fp16.safetensors": false,
		"seedvr2-2x":                                   false,
		"rosto-mao":                                    false,
		"sdxl-inpaint":                                 false,
		"qwen21-edit":                                  false,
		"upscale-4x":                                   false,
	}
	for m, quer := range casos {
		if got := expandeNoLocal(m); got != quer {
			t.Errorf("expandeNoLocal(%q) = %v, quer %v", m, got, quer)
		}
	}
}

func TestEstiloFotografico(t *testing.T) {
	for _, s := range []string{"", "realista", "cinematico"} {
		if !estiloFotografico(s) {
			t.Errorf("%q deveria ser fotográfico", s)
		}
	}
	for _, s := range []string{"anime", "3d", "pintura", "produto"} {
		if estiloFotografico(s) {
			t.Errorf("%q não deveria ser fotográfico", s)
		}
	}
}

// O Z-Image desenhou uma câmera IMAX na cena quando a reescrita citou o corpo da câmera
// (teste de 06/12). A regra BUDO local só pode falar do efeito visível, nunca do aparelho.
func TestBudoLocalNaoCitaCamera(t *testing.T) {
	for _, proibido := range []string{"camera body", "ARRI", "IMAX", "Alexa"} {
		if strings.Contains(budoFotoLocal, proibido) {
			t.Errorf("budoFotoLocal cita %q — o modelo local desenha o objeto", proibido)
		}
	}
}
