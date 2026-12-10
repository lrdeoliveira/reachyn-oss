package image

import (
	"math"
	"strings"
)

// FLUX 3 Image Klein no ComfyUI (2026-12-10): pesos abertos rodando na GPU do GPU grande.
// Dois grafos, convertidos dos templates oficiais do ComfyUI:
//
//	flux3-t2i  → "image_flux3_klein_t2i": 50 passos, CFG 3.5, euler/simple, negativo vazio (o
//	             template diz "empty = reference default"), latente EmptyFlux2LatentImage.
//	flux3-edit → "image_flux3_klein_image_edit": a referência entra pelo ReferenceMultiLatent
//	             (redimensionada pra ~1 MP, aspecto mantido) e o latente vazio sai DELA, então a
//	             saída segue o formato da referência. 50 passos, CFG 1.0, euler/simple.
//
// O upsampler de prompt dos dois templates (TextGenerate + Qwen3.5 9B, atrás de um
// ComfySwitchNode) fica DE FORA: mais um arquivo de 9B e mais tempo por um ganho que o motor de
// texto do Reachyn já entrega (expandeNoLocal reescreve o pedido curto antes de chegar aqui).
//
// Pesos (pasta do ComfyUI → arquivo), huggingface.co/black-forest-labs/flux-3-image-klein-comfy
// (repositório FECHADO: aceitar a licença no HF e baixar com HF_TOKEN):
//
//	diffusion_models/flux3-image-klein-base-int8-convrot.safetensors
//	text_encoders/qwen3vl_4b_int8_convrot.safetensors
//	vae/flux2-vae.safetensors
const (
	flux3UNET = "flux3-image-klein-base-int8-convrot.safetensors"
	flux3CLIP = "qwen3vl_4b_int8_convrot.safetensors"
	flux3VAE  = "flux2-vae.safetensors"
)

// flux3Size — a conta do ResolutionSelector do template (1 MP, múltiplo de 16) pro aspecto pedido.
func flux3Size(aspect string) (w, h int) {
	ratios := map[string][2]float64{
		"1:1": {1, 1}, "16:9": {16, 9}, "9:16": {9, 16}, "4:3": {4, 3}, "3:4": {3, 4},
		"4:5": {4, 5}, "5:4": {5, 4}, "3:2": {3, 2}, "2:3": {2, 3},
	}
	r, ok := ratios[strings.TrimSpace(aspect)]
	if !ok {
		r = ratios["1:1"]
	}
	escala := math.Sqrt(1024 * 1024 / (r[0] * r[1]))
	return int(math.Round(r[0]*escala/16)) * 16, int(math.Round(r[1]*escala/16)) * 16
}

func flux3Loaders() map[string]any {
	return map[string]any{
		"unet": h3No("UNETLoader", map[string]any{
			"unet_name": zimageArquivo("COMFY_FLUX3_UNET", flux3UNET), "weight_dtype": "default"}),
		"clip": h3No("CLIPLoader", map[string]any{
			"clip_name": zimageArquivo("COMFY_FLUX3_CLIP", flux3CLIP), "type": "flux3", "device": "default"}),
		"vae": h3No("VAELoader", map[string]any{"vae_name": zimageArquivo("COMFY_FLUX3_VAE", flux3VAE)}),
	}
}

// flux3T2IGraph — texto → imagem.
func flux3T2IGraph(prompt, aspect string, seed int64) map[string]any {
	w, h := flux3Size(aspect)
	g := flux3Loaders()
	g["pos"] = h3No("CLIPTextEncode", map[string]any{"clip": []any{"clip", 0}, "text": prompt})
	g["neg"] = h3No("CLIPTextEncode", map[string]any{"clip": []any{"clip", 0}, "text": ""})
	g["lat"] = h3No("EmptyFlux2LatentImage", map[string]any{"width": w, "height": h, "batch_size": 1})
	g["7"] = h3No("KSampler", map[string]any{
		"model": []any{"unet", 0}, "positive": []any{"pos", 0}, "negative": []any{"neg", 0},
		"latent_image": []any{"lat", 0}, "seed": seed, "steps": 50, "cfg": 3.5,
		"sampler_name": "euler", "scheduler": "simple", "denoise": 1.0})
	g["8"] = h3No("VAEDecode", map[string]any{"samples": []any{"7", 0}, "vae": []any{"vae", 0}})
	g["9"] = h3No("SaveImage", map[string]any{"images": []any{"8", 0}, "filename_prefix": "foxassets_comfy"})
	return g
}

// flux3EditPrompt — o modelo de edição se refere à imagem como <ref_image_0> (é o que o nó de
// layout do template escreve: "In <ref_image_0>, change ..."). Instrução que não cita a imagem
// ganha esse começo.
func flux3EditPrompt(prompt string) string {
	p := strings.TrimSpace(prompt)
	if strings.Contains(p, "<ref_image") {
		return p
	}
	return "In <ref_image_0>, " + p
}

// flux3EditGraph — edição guiada pela referência.
func flux3EditGraph(prompt, refName string, seed int64) map[string]any {
	g := flux3Loaders()
	g["11"] = h3No("LoadImage", map[string]any{"image": refName})
	g["pos"] = h3No("CLIPTextEncode", map[string]any{"clip": []any{"clip", 0}, "text": flux3EditPrompt(prompt)})
	g["neg"] = h3No("CLIPTextEncode", map[string]any{"clip": []any{"clip", 0}, "text": ""})
	g["ref"] = h3No("ReferenceMultiLatent", map[string]any{
		"positive": []any{"pos", 0}, "negative": []any{"neg", 0}, "vae": []any{"vae", 0},
		"resolution": "resize", "resolution.megapixels": 1.0, "images.image0": []any{"11", 0}})
	g["7"] = h3No("KSampler", map[string]any{
		"model": []any{"unet", 0}, "positive": []any{"ref", 0}, "negative": []any{"ref", 1},
		"latent_image": []any{"ref", 2}, "seed": seed, "steps": 50, "cfg": 1.0,
		"sampler_name": "euler", "scheduler": "simple", "denoise": 1.0})
	g["8"] = h3No("VAEDecode", map[string]any{"samples": []any{"7", 0}, "vae": []any{"vae", 0}})
	g["9"] = h3No("SaveImage", map[string]any{"images": []any{"8", 0}, "filename_prefix": "foxassets_comfy"})
	return g
}
