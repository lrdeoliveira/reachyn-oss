package image

import "strings"

// MiniMax H3 no ComfyUI (2026-12-10): pesos ABERTOS rodando na GPU do GPU grande. Não usa
// conta nem crédito de ninguém. Dois grafos, convertidos dos templates oficiais do ComfyUI:
//
//	h3-t2i  → "image_minimax_h3_t2i": o modelo de VÍDEO (fl2va) gerando um quadro só. 30 passos,
//	          res_multistep, sem o LoRA turbo (o template deixa desligado em imagem: o turbo é
//	          ajustado pra vídeo e perde textura fina). Sem negativo: BasicGuider, CFG embutido.
//	h3-edit → "image_minimax_h3_image_edit": o modelo de IMAGEM (MiniMax-H3-Image), 6 passos,
//	          CFG 1.0, euler/simple (checkpoint destilado; o negativo é um ConditioningZeroOut
//	          que nunca é lido). O ramo do template que reescreve a instrução com outro modelo
//	          de texto (TextGenerateV2 + Qwen3.5 9B) fica DE FORA: mais 1 arquivo e mais tempo
//	          por um ganho que aqui o próprio motor de texto do Reachyn já entrega.
//
// Pesos (pasta do ComfyUI → arquivo), todos em huggingface.co/Comfy-Org:
//
//	h3-t2i : diffusion_models/minimax_h3_fl2va_pruned_int8_convrot.safetensors (MiniMax-H3)
//	         text_encoders/qwen3vl_32b_minimax_h3_nvfp4_awq.safetensors        (MiniMax-H3)
//	         vae/minimax_h3_video_vae_fp16.safetensors                        (MiniMax-H3)
//	h3-edit: diffusion_models/minimax_h3_image_pruned_int8_convrot.safetensors (MiniMax-H3-Image)
//	         text_encoders/qwen3vl_32b_minimax_h3_int8_convrot.safetensors     (MiniMax-H3)
//	         vae/minimax_h3_image_vae_fp16.safetensors                        (MiniMax-H3-Image)
const (
	h3T2IUNET  = "minimax_h3_fl2va_pruned_int8_convrot.safetensors"
	h3T2ICLIP  = "qwen3vl_32b_minimax_h3_nvfp4_awq.safetensors"
	h3T2IVAE   = "minimax_h3_video_vae_fp16.safetensors"
	h3EditUNET = "minimax_h3_image_pruned_int8_convrot.safetensors"
	h3EditCLIP = "qwen3vl_32b_minimax_h3_int8_convrot.safetensors"
	h3EditVAE  = "minimax_h3_image_vae_fp16.safetensors"
)

func h3No(classe string, in map[string]any) map[string]any {
	return map[string]any{"class_type": classe, "inputs": in}
}

// h3T2IGraph — texto → imagem com o H3. Tamanho = os buckets de ~1 MP do comfySize (todos
// múltiplos de 32, que é o que o latente do H3 exige). O "comfy kitchen attention" é o do
// template; numa GPU sem ele o próprio nó cai no PyTorch com um aviso, sem falhar o grafo.
func h3T2IGraph(prompt, aspect string, seed int64) map[string]any {
	w, h := comfySize(aspect)
	return map[string]any{
		"unet": h3No("UNETLoader", map[string]any{
			"unet_name": zimageArquivo("COMFY_H3_UNET", h3T2IUNET), "weight_dtype": "default"}),
		"clip": h3No("CLIPLoader", map[string]any{
			"clip_name": zimageArquivo("COMFY_H3_CLIP", h3T2ICLIP), "type": "minimax", "device": "default"}),
		"vae":  h3No("VAELoader", map[string]any{"vae_name": zimageArquivo("COMFY_H3_VAE", h3T2IVAE)}),
		"attn": h3No("ModelAttentionBackend", map[string]any{"model": []any{"unet", 0}, "attention": "comfy kitchen attention"}),
		"pos":  h3No("CLIPTextEncode", map[string]any{"clip": []any{"clip", 0}, "text": prompt}),
		"lat":  h3No("EmptyLatentImage", map[string]any{"width": w, "height": h, "batch_size": 1}),
		"guider": h3No("BasicGuider", map[string]any{
			"model": []any{"attn", 0}, "conditioning": []any{"pos", 0}}),
		"noise":   h3No("RandomNoise", map[string]any{"noise_seed": seed}),
		"sampler": h3No("KSamplerSelect", map[string]any{"sampler_name": "res_multistep"}),
		"sigmas": h3No("BasicScheduler", map[string]any{
			"model": []any{"attn", 0}, "scheduler": "simple", "steps": 30, "denoise": 1.0}),
		"samp": h3No("SamplerCustomAdvanced", map[string]any{
			"noise": []any{"noise", 0}, "guider": []any{"guider", 0}, "sampler": []any{"sampler", 0},
			"sigmas": []any{"sigmas", 0}, "latent_image": []any{"lat", 0}}),
		// O latente do H3 é áudio+vídeo; o quadro sai do lado de vídeo.
		"sep": h3No("LTXVSeparateAVLatent", map[string]any{"av_latent": []any{"samp", 0}}),
		"8":   h3No("VAEDecode", map[string]any{"samples": []any{"sep", 0}, "vae": []any{"vae", 0}}),
		"9":   h3No("SaveImage", map[string]any{"images": []any{"8", 0}, "filename_prefix": "foxassets_comfy"}),
	}
}

// h3EditPrompt — o modelo de edição se refere à imagem como <Picture 1>. Instrução que não cita
// a imagem ganha o mesmo cabeçalho que o ComfyUI usa no nó irmão (PH3_IMAGE_EDIT).
func h3EditPrompt(prompt string) string {
	p := strings.TrimSpace(prompt)
	if strings.Contains(p, "<Picture") {
		return p
	}
	return "Edit <Picture 1>. " + p
}

// h3EditGraph — edição guiada pela referência. width/height = 0: o nó usa o tamanho da imagem
// depois da escala de referência dele (lado menor entre 1024 e 2048, múltiplo de 32), então a
// saída segue o formato da referência e o aspecto pedido é ignorado de propósito.
func h3EditGraph(prompt, refName string, seed int64) map[string]any {
	return map[string]any{
		"unet": h3No("UNETLoader", map[string]any{
			"unet_name": zimageArquivo("COMFY_H3_EDIT_UNET", h3EditUNET), "weight_dtype": "default"}),
		"clip": h3No("CLIPLoader", map[string]any{
			"clip_name": zimageArquivo("COMFY_H3_EDIT_CLIP", h3EditCLIP), "type": "minimax", "device": "default"}),
		"vae": h3No("VAELoader", map[string]any{"vae_name": zimageArquivo("COMFY_H3_EDIT_VAE", h3EditVAE)}),
		"11":  h3No("LoadImage", map[string]any{"image": refName}),
		"cond": h3No("MiniMaxH3ImageConditioning", map[string]any{
			"clip": []any{"clip", 0}, "vae": []any{"vae", 0}, "prompt": h3EditPrompt(prompt),
			"width": 0, "height": 0, "images.image_1": []any{"11", 0}}),
		"neg": h3No("ConditioningZeroOut", map[string]any{"conditioning": []any{"cond", 0}}),
		"7": h3No("KSampler", map[string]any{
			"model": []any{"unet", 0}, "positive": []any{"cond", 0}, "negative": []any{"neg", 0},
			"latent_image": []any{"cond", 1}, "seed": seed, "steps": 6, "cfg": 1.0,
			"sampler_name": "euler", "scheduler": "simple", "denoise": 1.0}),
		"8": h3No("VAEDecode", map[string]any{"samples": []any{"7", 0}, "vae": []any{"vae", 0}}),
		"9": h3No("SaveImage", map[string]any{"images": []any{"8", 0}, "filename_prefix": "foxassets_comfy"}),
	}
}
