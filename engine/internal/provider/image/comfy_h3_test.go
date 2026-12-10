package image

import (
	"testing"
)

func h3In(g map[string]any, no string) map[string]any {
	return g[no].(map[string]any)["inputs"].(map[string]any)
}

// h3-t2i segue o template: modelo de vídeo do H3, 30 passos res_multistep, quadro tirado do
// lado de vídeo do latente, sem LoRA e sem corrente SDXL.
func TestComfyGraphH3T2I(t *testing.T) {
	t.Setenv("COMFY_LORA", "pixel.safetensors:0.9")
	g, err := comfyGraph("h3-t2i", "a red fox in snow", "", "9:16", 42, "", "")
	if err != nil {
		t.Fatal(err)
	}
	if h3In(g, "unet")["unet_name"] != h3T2IUNET || h3In(g, "clip")["clip_name"] != h3T2ICLIP ||
		h3In(g, "clip")["type"] != "minimax" || h3In(g, "vae")["vae_name"] != h3T2IVAE {
		t.Errorf("pesos fora do template: %v %v %v", h3In(g, "unet"), h3In(g, "clip"), h3In(g, "vae"))
	}
	if s := h3In(g, "sigmas"); s["steps"] != 30 || s["scheduler"] != "simple" {
		t.Errorf("agendador: %v", s)
	}
	if h3In(g, "sampler")["sampler_name"] != "res_multistep" || h3In(g, "noise")["noise_seed"] != int64(42) {
		t.Error("amostrador/semente errados")
	}
	if lat := h3In(g, "lat"); lat["width"] != 768 || lat["height"] != 1344 {
		t.Errorf("9:16 virou %v×%v", lat["width"], lat["height"])
	}
	for _, v := range g {
		no := v.(map[string]any)
		in := no["inputs"].(map[string]any)
		for _, k := range []string{"width", "height"} {
			if n, ok := in[k].(int); ok && n%32 != 0 {
				t.Errorf("%s=%d não é múltiplo de 32", k, n)
			}
		}
		if c := no["class_type"]; c == "LoraLoader" || c == "LoraLoaderModelOnly" || c == "CheckpointLoaderSimple" {
			t.Errorf("nó estranho ao H3 no grafo: %v", c)
		}
	}
	if h3In(g, "8")["samples"].([]any)[0] != "sep" || h3In(g, "pos")["text"] != "a red fox in snow" {
		t.Error("decodificação ou prompt fora do lugar")
	}
}

// h3-edit exige a referência, liga ela ao image_1 do nó de conditioning e roda 6 passos cfg 1.
func TestComfyGraphH3Edit(t *testing.T) {
	if _, err := comfyGraph("h3-edit", "make it night", "", "1:1", 1, "", ""); err == nil {
		t.Fatal("h3-edit sem referência deveria falhar")
	}
	g, err := comfyGraph("h3-edit", "make it night", "", "1:1", 9, "ref.png", "")
	if err != nil {
		t.Fatal(err)
	}
	if h3In(g, "11")["image"] != "ref.png" {
		t.Error("LoadImage sem a referência")
	}
	c := h3In(g, "cond")
	if c["images.image_1"].([]any)[0] != "11" || c["width"] != 0 || c["height"] != 0 {
		t.Errorf("conditioning: %v", c)
	}
	if c["prompt"] != "Edit <Picture 1>. make it night" {
		t.Errorf("prompt: %q", c["prompt"])
	}
	k := h3In(g, "7")
	if k["steps"] != 6 || k["cfg"] != 1.0 || k["sampler_name"] != "euler" || k["seed"] != int64(9) {
		t.Errorf("sampler: %v", k)
	}
	if k["negative"].([]any)[0] != "neg" || k["latent_image"].([]any)[0] != "cond" {
		t.Error("negativo/latente fora do template")
	}
	if h3In(g, "unet")["unet_name"] != h3EditUNET || h3In(g, "clip")["clip_name"] != h3EditCLIP || h3In(g, "vae")["vae_name"] != h3EditVAE {
		t.Error("pesos do H3-Image errados")
	}
	if got := h3EditPrompt("swap <Picture 1> sky"); got != "swap <Picture 1> sky" {
		t.Errorf("instrução que já cita a imagem não deveria mudar: %q", got)
	}
}
