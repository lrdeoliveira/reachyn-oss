package video

import (
	"math"
	"strconv"
	"strings"
)

// LTX-2.5 imagem → vídeo COM SOM, pesos abertos no ComfyUI (2026-12-10), pra GPU do servidor remoto
// Turbo (G4). Receita do template oficial "video_ltx2_5_i2v", em DOIS estágios:
//
//  1. metade da resolução final: a imagem entra no latente (LTXVImgToVideoInplace, força 0.7)
//     junto de um latente de áudio vazio; 8 passos euler_ancestral com sigmas manuais.
//  2. o lado de vídeo sobe 2× no latente (upscaler próprio do LTX), a imagem entra de novo com
//     força 1.0 e o par vídeo+áudio é refinado em 3 passos (sigmas 0.85 → 0) com semente fixa.
//
// Guia de CFG duplo (vídeo 1, áudio 1: checkpoint destilado). O ramo do template que reescreve o
// prompt com outro modelo (TextGenerateLTX2Prompt + gemma4_e2b, atrás de um ComfySwitchNode) fica
// DE FORA: o prompt do usuário vai direto pro CLIPTextEncode. Negativo = o do template.
//
// Pesos (pasta do ComfyUI → arquivo), huggingface.co/Lightricks/LTX-2.5 (repositório FECHADO:
// aceitar a licença no HF e baixar com HF_TOKEN):
//
//	diffusion_models/ltx-2.5-22b-distilled-transformer-comfy-int8-convrot.safetensors
//	text_encoders/gemma4-12b-with-proj-ltx-2.5-comfy-int8-convrot.safetensors
//	vae/ltx-2.5-video-vae-bf16.safetensors
//	vae/ltx-2.5-audio-vae-bf16.safetensors
//	latent_upscale_models/ltx-2.5-latent-spatial-upscaler-x2-bf16-1.0.safetensors
//
// Fora (ramo desligado): text_encoders/gemma4_e2b_it_int8_convrot.safetensors (Comfy-Org/gemma-4).
const ltx25Model = "ltx25-i2v"

const (
	ltx25UNET     = "ltx-2.5-22b-distilled-transformer-comfy-int8-convrot.safetensors"
	ltx25CLIP     = "gemma4-12b-with-proj-ltx-2.5-comfy-int8-convrot.safetensors"
	ltx25VAE      = "ltx-2.5-video-vae-bf16.safetensors"
	ltx25VAESom   = "ltx-2.5-audio-vae-bf16.safetensors"
	ltx25Upscaler = "ltx-2.5-latent-spatial-upscaler-x2-bf16-1.0.safetensors"
	ltx25FPS      = 24
	ltx25Negative = "pc game, console game, video game, cartoon, childish, ugly"
	ltx25Sigmas1  = "1.0, 0.99375, 0.9875, 0.98125, 0.975, 0.909375, 0.725, 0.421875, 0.0"
	ltx25Sigmas2  = "0.85, 0.7250, 0.4219, 0.0"
)

// ltx25Size — o ResolutionSelector do template (0,9 MP, múltiplo de 32) = a saída FINAL. O 1º
// estágio roda na metade (a conta "a/2" do template) e o upscaler latente devolve o tamanho cheio.
func ltx25Size(aspect string) (w, h int) {
	switch strings.TrimSpace(aspect) {
	case "9:16":
		return 736, 1280
	case "1:1":
		return 960, 960
	}
	return 1280, 736
}

// ltx25Frames — segundos × 24 + 1 (a conta "a * b + 1" do template), que já cai na grade 8n+1
// do modelo para segundos inteiros. Faixa aceita: 3 a 10 s; o resto é trazido pra dentro.
func ltx25Frames(duration string) int {
	s, err := strconv.ParseFloat(strings.TrimSuffix(strings.TrimSpace(duration), "s"), 64)
	if err != nil || s <= 0 {
		s = 5
	}
	s = math.Min(math.Max(math.Round(s), 3), 10)
	return int(s)*ltx25FPS + 1
}

func ltx25Graph(prompt, aspect, imageName string, seed int64, frames int) map[string]any {
	w, h := ltx25Size(aspect)
	no := func(classe string, in map[string]any) map[string]any {
		return map[string]any{"class_type": classe, "inputs": in}
	}
	return map[string]any{
		"img": no("LoadImage", map[string]any{"image": imageName}),
		"rsz": no("ResizeImageMaskNode", map[string]any{
			"input": []any{"img", 0}, "resize_type": "scale longer dimension",
			"resize_type.longer_size": 1536, "scale_method": "lanczos"}),
		"pre":  no("LTXVPreprocess", map[string]any{"image": []any{"rsz", 0}, "img_compression": 18}),
		"unet": no("UNETLoader", map[string]any{"unet_name": ltx25UNET, "weight_dtype": "default"}),
		"vae":  no("VAELoader", map[string]any{"vae_name": ltx25VAE}),
		"avae": no("VAELoader", map[string]any{"vae_name": ltx25VAESom}),
		"clip": no("CLIPLoader", map[string]any{"clip_name": ltx25CLIP, "type": "ltxv", "device": "default"}),
		"up":   no("LatentUpscaleModelLoader", map[string]any{"model_name": ltx25Upscaler}),
		"pos":  no("CLIPTextEncode", map[string]any{"clip": []any{"clip", 0}, "text": strings.TrimSpace(prompt)}),
		"neg":  no("CLIPTextEncode", map[string]any{"clip": []any{"clip", 0}, "text": ltx25Negative}),
		"cond": no("LTXVConditioning", map[string]any{
			"positive": []any{"pos", 0}, "negative": []any{"neg", 0}, "frame_rate": float64(ltx25FPS)}),

		// ── estágio 1: metade da resolução ──
		"lat1": no("EmptyLTXVLatentVideo", map[string]any{"width": w / 2, "height": h / 2, "length": frames, "batch_size": 1}),
		"i2v1": no("LTXVImgToVideoInplace", map[string]any{
			"vae": []any{"vae", 0}, "image": []any{"pre", 0}, "latent": []any{"lat1", 0}, "strength": 0.7, "bypass": false}),
		"aud": no("LTXVEmptyLatentAudio", map[string]any{
			"audio_vae": []any{"avae", 0}, "frames_number": frames, "frame_rate": ltx25FPS, "batch_size": 1}),
		"av1": no("LTXVConcatAVLatent", map[string]any{"video_latent": []any{"i2v1", 0}, "audio_latent": []any{"aud", 0}}),
		"g1": no("LTXVDualCFGGuider", map[string]any{
			"model": []any{"unet", 0}, "positive": []any{"cond", 0}, "negative": []any{"cond", 1}, "video_cfg": 1.0, "audio_cfg": 1.0}),
		"noise1": no("RandomNoise", map[string]any{"noise_seed": seed}),
		"samp1":  no("KSamplerSelect", map[string]any{"sampler_name": "euler_ancestral"}),
		"sig1":   no("ManualSigmas", map[string]any{"sigmas": ltx25Sigmas1}),
		"s1": no("SamplerCustomAdvanced", map[string]any{
			"noise": []any{"noise1", 0}, "guider": []any{"g1", 0}, "sampler": []any{"samp1", 0},
			"sigmas": []any{"sig1", 0}, "latent_image": []any{"av1", 0}}),
		"sep1": no("LTXVSeparateAVLatent", map[string]any{"av_latent": []any{"s1", 0}}),

		// ── estágio 2: 2× no latente e refino ──
		"ups": no("LTXVLatentUpsampler", map[string]any{
			"samples": []any{"sep1", 0}, "upscale_model": []any{"up", 0}, "vae": []any{"vae", 0}}),
		"i2v2": no("LTXVImgToVideoInplace", map[string]any{
			"vae": []any{"vae", 0}, "image": []any{"pre", 0}, "latent": []any{"ups", 0}, "strength": 1.0, "bypass": false}),
		"av2": no("LTXVConcatAVLatent", map[string]any{"video_latent": []any{"i2v2", 0}, "audio_latent": []any{"sep1", 1}}),
		"g2": no("LTXVDualCFGGuider", map[string]any{
			"model": []any{"unet", 0}, "positive": []any{"cond", 0}, "negative": []any{"cond", 1}, "video_cfg": 1.0, "audio_cfg": 1.0}),
		"noise2": no("RandomNoise", map[string]any{"noise_seed": 42}),
		"samp2":  no("KSamplerSelect", map[string]any{"sampler_name": "euler_ancestral"}),
		"sig2":   no("ManualSigmas", map[string]any{"sigmas": ltx25Sigmas2}),
		"s2": no("SamplerCustomAdvanced", map[string]any{
			"noise": []any{"noise2", 0}, "guider": []any{"g2", 0}, "sampler": []any{"samp2", 0},
			"sigmas": []any{"sig2", 0}, "latent_image": []any{"av2", 0}}),
		"sep2": no("LTXVSeparateAVLatent", map[string]any{"av_latent": []any{"s2", 0}}),

		// ── saída ──
		"dec": no("VAEDecodeTiled", map[string]any{
			"samples": []any{"sep2", 0}, "vae": []any{"vae", 0},
			"tile_size": 512, "overlap": 64, "temporal_size": 64, "temporal_overlap": 16}),
		"adec": no("LTXVAudioVAEDecode", map[string]any{"samples": []any{"sep2", 1}, "audio_vae": []any{"avae", 0}}),
		"vid":  no("CreateVideo", map[string]any{"images": []any{"dec", 0}, "audio": []any{"adec", 0}, "fps": float64(ltx25FPS)}),
		"out": no("SaveVideo", map[string]any{
			"video": []any{"vid", 0}, "filename_prefix": "video/ltx25", "format": "auto", "codec": "auto"}),
	}
}
