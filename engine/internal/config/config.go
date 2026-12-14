// Package config carrega a configuração do engine a partir do ambiente.
// Todos os segredos vêm do .env do mono (fonte única) — nada hardcoded.
package config

import (
	"log"
	"os"
	"strings"

	"github.com/redfoxcode/reachyn/engine/internal/provider/higgsfield"
)

type Config struct {
	Port              string
	Tavily            string
	Brave             string
	YouTube           string // chave da API de dados do YouTube (prova de procura do piloto)
	ScrapeCreators    string
	Jina              string
	Ollama            string
	Minimax           string
	Elevenlabs        string
	Google            string // chave do provedor de vídeo premium (Veo) — env GOOGLE_API_KEY / GEMINI_API_KEY
	Magnific          string // chave do Magnific (imagem/upscale/vídeo) — env MAGNIFIC_API_KEY
	Heygen            string // chave do HeyGen (vídeo/avatar) — env HEYGEN_API_KEY
	Higgsfield        string // chave do Higgsfield, como foi copiada de open.higgsfield.ai (imagem/vídeo) — env HIGGSFIELD_API_KEY (+ HIGGSFIELD_API_SECRET se vier separada)
	Tripo             string // API da Tripo (malha 3D por nuvem, modelo "tripo") — env TRIPO_API_KEY
	Meshy             string // API do Meshy (malha 3D por nuvem, modelo "meshy"; exige plano Pro) — env MESHY_API_KEY
	Kie               string // chave do KIE.ai (agregador multi-modal) — env KIE_API_KEY
	RunningHub        string // chave da RunningHub (motion transfer via workflow ComfyUI curado) — env RUNNINGHUB_API_KEY
	FFmpegURL         string // stack de mídia, por NOME de serviço (nunca IP fixo)
	FFmpegToken       string // X-Service-Token p/ o ffmpeg-service (AUD-008)
	CliBridgeURL      string // sidecar de CLIs no HOST — vazio = desligado
	CliBridgeToken    string // X-Bridge-Token do cli-bridge
	CliBridgeMacURL   string // 2º sidecar opcional (adapter prefixado) — vazio = desligado
	CliBridgeMacToken string // X-Bridge-Token do 2º sidecar
	CliTextCLI        string // adapter da linha de TEXTO no bridge — env CLI_TEXT_CLI (default claude)
	CliTextFastCLI    string // adapter da linha RÁPIDA de texto — env CLI_TEXT_CLI_FAST (default codex)
	GoogleBaseURL     string // base da API Google AI Studio (default https://generativelanguage.googleapis.com/v1beta)
	GoogleModel       string // model LLM do Google AI Studio (default gemini-3.8-flash)
	ComfyURL          string // servidor ComfyUI (URL base) — vazio = desligado
	MLX3DURL          string // sidecar opcional de malha 3D (MLX) — vazio = desligado
	AdminToken        string // protege /v1/admin/* (compartilhado com o console)
	ConsoleURL        string // console interno (boot-fetch das chaves de geração)
}

func Load() Config {
	return Config{
		Port:              envOr("PORT", "8080"),
		Tavily:            os.Getenv("TAVILY_API_KEY"),
		Brave:             os.Getenv("BRAVE_API_KEY"),
		YouTube:           os.Getenv("YOUTUBE_API_KEY"),
		ScrapeCreators:    os.Getenv("SCRAPECREATORS_API_KEY"),
		Jina:              os.Getenv("JINA_API_KEY"),
		Ollama:            os.Getenv("OLLAMA_API_KEY"),
		Minimax:           os.Getenv("MINIMAX_API_KEY"),
		Elevenlabs:        os.Getenv("ELEVENLABS_API_KEY"),
		Google:            envOr("GOOGLE_API_KEY", os.Getenv("GEMINI_API_KEY")), // vídeo premium (Veo); fallback p/ GEMINI_API_KEY
		Magnific:          os.Getenv("MAGNIFIC_API_KEY"),
		Heygen:            os.Getenv("HEYGEN_API_KEY"),
		Higgsfield:        higgsfield.JoinCredential(os.Getenv("HIGGSFIELD_API_KEY"), os.Getenv("HIGGSFIELD_API_SECRET")),
		Tripo:             os.Getenv("TRIPO_API_KEY"),
		Meshy:             os.Getenv("MESHY_API_KEY"),
		Kie:               os.Getenv("KIE_API_KEY"),
		RunningHub:        os.Getenv("RUNNINGHUB_API_KEY"),
		FFmpegURL:         envOr("MEDIA_FFMPEG_URL", "http://ffmpeg-service:7788"),
		FFmpegToken:       os.Getenv("FFMPEG_SERVICE_TOKEN"),
		CliBridgeURL:      os.Getenv("CLI_BRIDGE_URL"),
		CliBridgeToken:    os.Getenv("CLI_BRIDGE_TOKEN"),
		CliBridgeMacURL:   os.Getenv("CLI_BRIDGE_MAC_URL"),
		CliBridgeMacToken: os.Getenv("CLI_BRIDGE_MAC_TOKEN"),
		CliTextCLI:        semMmx(envOr("CLI_TEXT_CLI", "claude"), "claude"),
		CliTextFastCLI:    semMmx(envOr("CLI_TEXT_CLI_FAST", "codex"), "codex"),
		GoogleBaseURL:     envOr("GOOGLE_BASE_URL", "https://generativelanguage.googleapis.com/v1beta"),
		GoogleModel:       envOr("GOOGLE_MODEL", "gemini-3.8-flash"),
		ComfyURL:          os.Getenv("COMFY_URL"),
		MLX3DURL:          os.Getenv("MLX_3D_URL"),
		AdminToken:        os.Getenv("ENGINE_ADMIN_TOKEN"),
		ConsoleURL:        envOr("CONSOLE_INTERNAL_URL", "http://console:8000"),
	}
}

func envOr(k, def string) string {
	if v := os.Getenv(k); v != "" {
		return v
	}
	return def
}

// semMmx — o adapter "mmx" (conta MiniMax) saiu do Reachyn em 2026-12-09. Um .env antigo que
// ainda o aponte como CLI de texto passa a valer `padrao`, com aviso no log: a conta é do
// outro produto e não pode voltar a ser gasta por uma variável esquecida.
func semMmx(valor, padrao string) string {
	if v := strings.ToLower(strings.TrimSpace(valor)); v == "mmx" || strings.HasPrefix(v, "mmx-") {
		log.Printf("config: CLI de texto %q não é mais aceita (MiniMax fora do Reachyn) — usando %q", valor, padrao)

		return padrao
	}

	return valor
}
