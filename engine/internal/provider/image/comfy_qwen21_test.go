package image

import (
	"testing"
)

func TestComfyGraphQwen21T2I(t *testing.T) {
	t.Setenv("COMFY_QWEN_LORA", "")
	g, err := comfyGraph("qwen21-t2i", "cinematic portrait", "", "16:9", 42, "", "")
	if err != nil {
		t.Fatalf("erro inesperado: %v", err)
	}
	sampler := g["7"].(map[string]any)["inputs"].(map[string]any)
	if sampler["steps"] != 25 {
		t.Fatalf("sem LoRA Turbo esperava 25 steps, veio %v", sampler["steps"])
	}
	if _, hasLora := g["2"]; hasLora {
		t.Fatalf("sem COMFY_QWEN_LORA não deveria inserir nó de LoRA")
	}
}

func TestComfyGraphQwen21WithTurboLora(t *testing.T) {
	t.Setenv("COMFY_QWEN_LORA", "qwen_2.1_turbo_4step.safetensors")
	g, err := comfyGraph("qwen21-t2i", "cinematic portrait", "", "1:1", 99, "", "")
	if err != nil {
		t.Fatalf("erro inesperado: %v", err)
	}
	sampler := g["7"].(map[string]any)["inputs"].(map[string]any)
	if sampler["steps"] != 4 {
		t.Fatalf("com LoRA Turbo esperava 4 steps, veio %v", sampler["steps"])
	}
	if _, hasLora := g["2"]; !hasLora {
		t.Fatalf("com COMFY_QWEN_LORA deveria inserir nó 2 (LoraLoaderModelOnly)")
	}
}

func TestComfyGraphQwen21EditRequiresRef(t *testing.T) {
	if _, err := comfyGraph("qwen21-edit", "change jacket to red", "", "1:1", 1, "", ""); err == nil {
		t.Fatalf("qwen21-edit sem referência deveria falhar")
	}
	g, err := comfyGraph("qwen21-edit", "change jacket to red", "", "1:1", 1, "ref.png", "")
	if err != nil {
		t.Fatalf("qwen21-edit com referência falhou: %v", err)
	}
	if g["11"].(map[string]any)["inputs"].(map[string]any)["image"] != "ref.png" {
		t.Fatalf("LoadImage não recebeu ref.png")
	}
}
