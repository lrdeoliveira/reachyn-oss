package image

import (
	"testing"
)

// flux3-t2i segue o template: 50 passos, CFG 3.5, euler/simple, latente do FLUX 2, sem o
// upsampler de prompt (nenhum TextGenerate no grafo) e sem a corrente de LoRA SDXL.
func TestComfyGraphFlux3T2I(t *testing.T) {
	t.Setenv("COMFY_LORA", "pixel.safetensors:0.9")
	g, err := comfyGraph("flux3-t2i", "a red fox in snow", "", "16:9", 9, "", "")
	if err != nil {
		t.Fatal(err)
	}
	if h3In(g, "unet")["unet_name"] != flux3UNET || h3In(g, "clip")["clip_name"] != flux3CLIP ||
		h3In(g, "clip")["type"] != "flux3" || h3In(g, "vae")["vae_name"] != flux3VAE {
		t.Errorf("pesos fora do template: %v %v %v", h3In(g, "unet"), h3In(g, "clip"), h3In(g, "vae"))
	}
	ks := h3In(g, "7")
	if ks["steps"] != 50 || ks["cfg"] != 3.5 || ks["sampler_name"] != "euler" || ks["scheduler"] != "simple" || ks["seed"] != int64(9) {
		t.Errorf("amostrador: %v", ks)
	}
	if lat := h3In(g, "lat"); lat["width"] != 1360 || lat["height"] != 768 {
		t.Errorf("16:9 virou %v×%v", lat["width"], lat["height"])
	}
	for id, v := range g {
		c := v.(map[string]any)["class_type"]
		if c == "TextGenerate" || c == "LoraLoader" {
			t.Errorf("nó %s (%v) não deveria estar no grafo", id, c)
		}
	}
}

func TestFlux3Size(t *testing.T) {
	for a, quer := range map[string][2]int{"1:1": {1024, 1024}, "16:9": {1360, 768}, "9:16": {768, 1360}, "banana": {1024, 1024}} {
		w, h := flux3Size(a)
		if w != quer[0] || h != quer[1] || w%16 != 0 || h%16 != 0 {
			t.Errorf("%s → %d×%d, queria %v", a, w, h, quer)
		}
	}
}

// flux3-edit: a referência entra pelo ReferenceMultiLatent e o latente sai dela; sem
// referência, erro claro.
func TestComfyGraphFlux3Edit(t *testing.T) {
	if _, err := comfyGraph("flux3-edit", "make it red", "", "1:1", 1, "", ""); err == nil {
		t.Fatal("flux3-edit sem referência deveria falhar")
	}
	g, err := comfyGraph("flux3-edit", "make the dress red", "", "9:16", 5, "ref.png", "")
	if err != nil {
		t.Fatal(err)
	}
	ref := h3In(g, "ref")
	if ref["resolution"] != "resize" || ref["resolution.megapixels"] != 1.0 || ref["images.image0"].([]any)[0] != "11" {
		t.Errorf("referência: %v", ref)
	}
	if h3In(g, "11")["image"] != "ref.png" {
		t.Error("LoadImage não aponta pra referência")
	}
	ks := h3In(g, "7")
	if ks["latent_image"].([]any)[0] != "ref" || ks["latent_image"].([]any)[1] != 2 || ks["cfg"] != 1.0 || ks["steps"] != 50 {
		t.Errorf("amostrador da edição: %v", ks)
	}
	if p := h3In(g, "pos")["text"]; p != "In <ref_image_0>, make the dress red" {
		t.Errorf("prompt da edição: %q", p)
	}
	if flux3EditPrompt("In <ref_image_0>, x") != "In <ref_image_0>, x" {
		t.Error("prompt que já cita a referência não deveria mudar")
	}
}
