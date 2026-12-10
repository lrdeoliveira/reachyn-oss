package video

import "strings"

// Pika H3 Flex LOCAL — adaptador de pesos abertos (LoRA) aplicado sobre o MiniMax H3 de
// primeiro/último quadro, rodando na GPU da máquina (ComfyUI). Gera vídeo JÁ COM SOM em 6 passos.
// Não usa conta nem crédito de ninguém: é o mesmo caminho local do Wan (ComfyPrevia), com outro
// grafo.
//
// Receita = o fluxo oficial `video_pika_h3_flex_fl2va` do ComfyUI: amostrador lcm, 6 passos com os
// sigmas abaixo e LoRA em força 1.0. Trocar por "6 passos" num agendador comum NÃO reproduz o
// modelo (aviso do próprio pacote de pesos).
const pikaFlexModel = "pika-h3-flex"

const (
	pikaFlexUNET   = "minimax_h3_fl2va_pruned_int8_convrot.safetensors"
	pikaFlexCLIP   = "qwen3vl_32b_minimax_h3_nvfp4_awq.safetensors"
	pikaFlexVAE    = "minimax_h3_video_vae_fp16.safetensors"
	pikaFlexVAESom = "minimax_h3_audio_vae_fp32.safetensors"
	pikaFlexLoRA   = "pika_h3_flex_fl2va_comfy_bf16.safetensors"
	pikaFlexSigmas = "1.0, 0.972973, 0.923077, 0.8, 0.571429, 0.333333, 0.0"
)

// pikaFlexSize — classe 480p, lados múltiplos de 32 (exigência do modelo). É o tamanho que cabe
// na memória do GPU pequena; formato desconhecido cai no paisagem.
func pikaFlexSize(aspect string) (w, h int) {
	switch strings.TrimSpace(aspect) {
	case "9:16":
		return 480, 832
	case "1:1":
		return 640, 640
	case "4:3":
		return 736, 544
	case "3:4":
		return 544, 736
	}
	return 832, 480
}

// pikaFlexFrames — quadros a 24 qps na grade 17k+5 do modelo. Fixo em 124 (≈5,17 s, o início do
// trecho treinado): medido no GPU pequena em 2026-12-09, 5 s em 832×480 levam 12 min 28 s. Dez
// segundos passariam dos 20 min que o job espera, então a duração pedida é ignorada de propósito
// e o catálogo anuncia só 5 s.
func pikaFlexFrames(string) int { return 124 }

// pikaFlexPrompt — o modelo foi treinado com este cabeçalho, que amarra a imagem ao instante
// zero do vídeo. Sem ele o primeiro quadro vira só "inspiração" e o clipe começa em outra cena.
func pikaFlexPrompt(prompt string) string {
	return "How the reference pictures align with the target video — Picture 1 (from Shot 1) aligns with the 0.00-second mark of the target video.\n\n" +
		"integrated_multimodal_description: [Shot 1] The shot begins exactly on Picture 1. " + strings.TrimSpace(prompt)
}

func pikaFlexGraph(prompt, aspect, imageName string, seed int64, frames int) map[string]any {
	w, h := pikaFlexSize(aspect)
	no := func(classe string, in map[string]any) map[string]any {
		return map[string]any{"class_type": classe, "inputs": in}
	}
	return map[string]any{
		"img":  no("LoadImage", map[string]any{"image": imageName}),
		"vae":  no("VAELoader", map[string]any{"vae_name": pikaFlexVAE}),
		"avae": no("VAELoader", map[string]any{"vae_name": pikaFlexVAESom}),
		"unet": no("UNETLoader", map[string]any{"unet_name": pikaFlexUNET, "weight_dtype": "default"}),
		"clip": no("CLIPLoader", map[string]any{"clip_name": pikaFlexCLIP, "type": "minimax", "device": "default"}),
		"lora": no("LoraLoaderModelOnly", map[string]any{"model": []any{"unet", 0}, "lora_name": pikaFlexLoRA, "strength_model": 1.0}),
		"i2v": no("MiniMaxH3ImageToVideo", map[string]any{
			"clip": []any{"clip", 0}, "vae": []any{"vae", 0}, "prompt": pikaFlexPrompt(prompt),
			"width": w, "height": h, "length": frames, "first_frame": []any{"img", 0}}),
		"guider":  no("BasicGuider", map[string]any{"model": []any{"lora", 0}, "conditioning": []any{"i2v", 0}}),
		"sampler": no("KSamplerSelect", map[string]any{"sampler_name": "lcm"}),
		"sigmas":  no("ManualSigmas", map[string]any{"sigmas": pikaFlexSigmas}),
		"noise":   no("RandomNoise", map[string]any{"noise_seed": seed}),
		"samp": no("SamplerCustomAdvanced", map[string]any{
			"noise": []any{"noise", 0}, "guider": []any{"guider", 0}, "sampler": []any{"sampler", 0},
			"sigmas": []any{"sigmas", 0}, "latent_image": []any{"i2v", 1}}),
		"dec":  no("VAEDecode", map[string]any{"samples": []any{"samp", 0}, "vae": []any{"vae", 0}}),
		"adec": no("VAEDecodeAudio", map[string]any{"samples": []any{"samp", 0}, "vae": []any{"avae", 0}}),
		"vid":  no("CreateVideo", map[string]any{"images": []any{"dec", 0}, "audio": []any{"adec", 0}, "fps": 24}),
		"out": no("SaveVideo", map[string]any{
			"video": []any{"vid", 0}, "filename_prefix": "video/pika_h3_flex", "format": "auto", "codec": "auto"}),
	}
}
