package image

import "testing"

func TestComfyGraphSD15(t *testing.T) {
	t.Setenv("COMFY_SD15_CKPT", "")
	t.Setenv("COMFY_LORA", "pixel-art-xl-v1.1.safetensors:0.9")
	g, err := comfyGraph("sd15-t2i", "a red fox in the forest", "", "16:9", 7, "", "")
	if err != nil {
		t.Fatalf("erro inesperado: %v", err)
	}
	ckpt := g["4"].(map[string]any)["inputs"].(map[string]any)["ckpt_name"]
	if ckpt != "v1-5-pruned-emaonly-fp16.safetensors" {
		t.Fatalf("checkpoint padrão errado: %v", ckpt)
	}
	lat := g["5"].(map[string]any)["inputs"].(map[string]any)
	if lat["width"] != 768 || lat["height"] != 448 {
		t.Fatalf("16:9 deveria ser 768x448, veio %vx%v", lat["width"], lat["height"])
	}
	sampler := g["3"].(map[string]any)["inputs"].(map[string]any)
	if sampler["steps"] != 20 {
		t.Fatalf("esperava 20 passos, veio %v", sampler["steps"])
	}
	if sampler["model"].([]any)[0] != "4" {
		t.Fatalf("LoRA SDXL não pode entrar no grafo SD 1.5: model vem de %v", sampler["model"])
	}
	if _, ok := g["41"]; ok {
		t.Fatalf("nó de LoRA SDXL vazou pro grafo SD 1.5")
	}
}

func TestComfyGraphSD15CkptPorEnv(t *testing.T) {
	t.Setenv("COMFY_SD15_CKPT", "dreamshaper_8.safetensors")
	g, err := comfyGraph("sd15-t2i", "castle", "", "1:1", 1, "", "")
	if err != nil {
		t.Fatalf("erro inesperado: %v", err)
	}
	if got := g["4"].(map[string]any)["inputs"].(map[string]any)["ckpt_name"]; got != "dreamshaper_8.safetensors" {
		t.Fatalf("COMFY_SD15_CKPT ignorado: %v", got)
	}
	lat := g["5"].(map[string]any)["inputs"].(map[string]any)
	if lat["width"] != 512 || lat["height"] != 512 {
		t.Fatalf("1:1 deveria ser 512x512, veio %vx%v", lat["width"], lat["height"])
	}
}

func TestComfyGraphCkptPorModelo(t *testing.T) {
	t.Setenv("COMFY_LORA", "")
	for _, wf := range []string{"sd15-t2i", "sdxl-t2i"} {
		g, err := comfyGraph(wf+"@dreamshaper_8.safetensors", "castle", "", "1:1", 1, "", "")
		if err != nil {
			t.Fatalf("%s: erro inesperado: %v", wf, err)
		}
		if got := g["4"].(map[string]any)["inputs"].(map[string]any)["ckpt_name"]; got != "dreamshaper_8.safetensors" {
			t.Fatalf("%s: checkpoint do catálogo ignorado: %v", wf, got)
		}
	}
	for _, ruim := range []string{
		"sd15-t2i@../../etc/passwd.safetensors",
		"sd15-t2i@sub/x.safetensors",
		"sd15-t2i@x.bin",
		"sd15-t2i@",
		"qwen21-t2i@x.safetensors", // "@" só vale em sd15/sdxl/zimage-*
		"zimage-t2i@../../etc/passwd.safetensors",
	} {
		if _, err := comfyGraph(ruim, "castle", "", "1:1", 1, "", ""); err == nil {
			t.Fatalf("%q deveria ser recusado", ruim)
		}
	}
}

func TestCliMinimaxInclueH3(t *testing.T) {
	if !cliMinimax("mmx") || !cliMinimax("mmx-h3-image") || cliMinimax("cursor") {
		t.Fatal("cliMinimax errado")
	}
}
