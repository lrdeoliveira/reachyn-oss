package video

import (
	"math"
	"strconv"
	"strings"
)

// MiniMax H3 imagem → vídeo COM SOM, pesos abertos no ComfyUI (2026-12-10). Feito pra GPU do
// GPU grande: canvas nativo de 768 px no lado menor, que o GPU pequena não aguenta. Irmão do
// Pika (comfy_pika.go): mesmo modelo-base, mas a receita é a do template oficial
// "video_minimax_h3_i2v" com o LoRA turbo de 8 passos ligado (no template é a chave "turbo").
//
// Pesos (pasta do ComfyUI → arquivo), huggingface.co/Comfy-Org/MiniMax-H3 salvo o LoRA:
//
//	diffusion_models/minimax_h3_fl2va_pruned_int8_convrot.safetensors
//	text_encoders/qwen3vl_32b_minimax_h3_nvfp4_awq.safetensors
//	vae/minimax_h3_video_vae_fp16.safetensors   (o template usa o int8_convrot; o fp16 é o mesmo
//	                                             VAE em precisão maior e já é baixado pro Pika e
//	                                             pro h3-t2i — um arquivo a menos no disco)
//	vae/minimax_h3_audio_vae_fp32.safetensors
//	loras/minimax_h3_fl2v_turbo_8step_v1.0_comfyui_bf16.safetensors
//	      (o template aponta huggingface.co/lightx2v/Minimax-h3-Turbo; Comfy-Org/MiniMax-H3/loras
//	       tem o mesmo nome)
const h3I2VModel = "h3-i2v"

const (
	h3I2VLoRA  = "minimax_h3_fl2v_turbo_8step_v1.0_comfyui_bf16.safetensors"
	h3I2VSteps = 8
)

// h3I2VSize — o adapt_canvas do próprio nó: lado menor 768, área até 768×1344, múltiplos de 32.
func h3I2VSize(aspect string) (w, h int) {
	switch strings.TrimSpace(aspect) {
	case "9:16":
		return 768, 1344
	case "1:1":
		return 768, 768
	case "4:3":
		return 1024, 768
	case "3:4":
		return 768, 1024
	}
	return 1344, 768
}

// h3I2VFrames — segundos → quadros a 24 qps, arredondado PRA CIMA na grade 17k+5 do modelo (a
// mesma conta do nó de expressão do template). Faixa treinada ≈ 5 a 15 s; fora dela o pedido é
// trazido pra dentro em vez de arriscar um clipe que o modelo nunca viu.
func h3I2VFrames(duration string) int {
	s, err := strconv.ParseFloat(strings.TrimSuffix(strings.TrimSpace(duration), "s"), 64)
	if err != nil || s <= 0 {
		s = 5
	}
	s = math.Min(math.Max(s, 5), 15)
	n := max(5, int(math.Round(s*24)))
	return n + (5-n%17+17)%17
}

func h3I2VGraph(prompt, aspect, imageName string, seed int64, frames int) map[string]any {
	w, h := h3I2VSize(aspect)
	no := func(classe string, in map[string]any) map[string]any {
		return map[string]any{"class_type": classe, "inputs": in}
	}
	return map[string]any{
		"img":  no("LoadImage", map[string]any{"image": imageName}),
		"vae":  no("VAELoader", map[string]any{"vae_name": pikaFlexVAE}),
		"avae": no("VAELoader", map[string]any{"vae_name": pikaFlexVAESom}),
		"unet": no("UNETLoader", map[string]any{"unet_name": pikaFlexUNET, "weight_dtype": "default"}),
		"clip": no("CLIPLoader", map[string]any{"clip_name": pikaFlexCLIP, "type": "minimax", "device": "default"}),
		"lora": no("LoraLoaderModelOnly", map[string]any{"model": []any{"unet", 0}, "lora_name": h3I2VLoRA, "strength_model": 1.0}),
		"i2v": no("MiniMaxH3ImageToVideo", map[string]any{
			"clip": []any{"clip", 0}, "vae": []any{"vae", 0}, "prompt": strings.TrimSpace(prompt),
			"width": w, "height": h, "length": frames, "first_frame": []any{"img", 0}}),
		"guider":  no("BasicGuider", map[string]any{"model": []any{"lora", 0}, "conditioning": []any{"i2v", 0}}),
		"sampler": no("KSamplerSelect", map[string]any{"sampler_name": "res_multistep"}),
		"sigmas": no("BasicScheduler", map[string]any{
			"model": []any{"lora", 0}, "scheduler": "simple", "steps": h3I2VSteps, "denoise": 1.0}),
		"noise": no("RandomNoise", map[string]any{"noise_seed": seed}),
		"samp": no("SamplerCustomAdvanced", map[string]any{
			"noise": []any{"noise", 0}, "guider": []any{"guider", 0}, "sampler": []any{"sampler", 0},
			"sigmas": []any{"sigmas", 0}, "latent_image": []any{"i2v", 1}}),
		"dec":  no("VAEDecode", map[string]any{"samples": []any{"samp", 0}, "vae": []any{"vae", 0}}),
		"adec": no("VAEDecodeAudio", map[string]any{"samples": []any{"samp", 0}, "vae": []any{"avae", 0}}),
		"vid":  no("CreateVideo", map[string]any{"images": []any{"dec", 0}, "audio": []any{"adec", 0}, "fps": 24}),
		"out": no("SaveVideo", map[string]any{
			"video": []any{"vid", 0}, "filename_prefix": "video/minimax_h3", "format": "auto", "codec": "auto"}),
	}
}
