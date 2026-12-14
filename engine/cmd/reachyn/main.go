// reachyn engine — geração de conteúdo + jobs de mídia + providers.
// F2: research/texto/imagem via providers (llm/rerank/image). F3+: jobs longos.
package main

import (
	"log"
	"net/http"
	"time"

	"github.com/redfoxcode/reachyn/engine/internal/api"
	"github.com/redfoxcode/reachyn/engine/internal/config"
	"github.com/redfoxcode/reachyn/engine/internal/content"
	"github.com/redfoxcode/reachyn/engine/internal/genkeys"
	"github.com/redfoxcode/reachyn/engine/internal/media"
	"github.com/redfoxcode/reachyn/engine/internal/provider/image"
	"github.com/redfoxcode/reachyn/engine/internal/provider/llm"
	"github.com/redfoxcode/reachyn/engine/internal/provider/mesh"
	"github.com/redfoxcode/reachyn/engine/internal/provider/motion"
	"github.com/redfoxcode/reachyn/engine/internal/provider/music"
	"github.com/redfoxcode/reachyn/engine/internal/provider/rerank"
	"github.com/redfoxcode/reachyn/engine/internal/provider/scraper"
	"github.com/redfoxcode/reachyn/engine/internal/provider/search"
	"github.com/redfoxcode/reachyn/engine/internal/provider/speech"
	"github.com/redfoxcode/reachyn/engine/internal/provider/video"
)

func main() {
	cfg := config.Load()

	// build reconstrói o serviço com as chaves de geração geridas no console sobrepostas
	// ao .env. As de pesquisa (tavily/brave/jina/scrapecreators) seguem do .env (BYOK por tenant
	// vai por request). Providers são clients HTTP baratos — reconstruir é instantâneo.
	// O MiniMax SAIU do Reachyn em 2026-12-09 (decisão do dono): a cota daquela conta é uma só
	// para texto, imagem e leitura de imagem, e o Reachyn a esvaziava, parando outro produto. Nenhum
	// cliente recebe mais a chave — nem a do .env, nem a gerida no console. Chave vazia faz cada
	// cliente responder "não configurado" em vez de chamar. Texto e leitura de imagem foram para
	// o Google; imagem padrão também (content.imagemPadrao).
	const semMinimax = ""
	build := func(k genkeys.Set) *content.Service {
		return content.New(
			search.New(cfg.Tavily, cfg.Brave, cfg.Jina).ComYouTube(cfg.YouTube),
			scraper.New(cfg.ScrapeCreators),
			llm.New(genkeys.Or(k.Ollama, cfg.Ollama), semMinimax, llm.LLMConfig{
				// base_url + model do LLM de texto vêm das chaves geridas no console (vazio → default no llm).
				MinimaxBaseURL: k.MinimaxBaseURL,
				MinimaxModel:   k.MinimaxModel,
				GoogleBaseURL:  genkeys.Or(k.GoogleBaseURL, cfg.GoogleBaseURL),
				GoogleModel:    genkeys.Or(k.GoogleModel, cfg.GoogleModel),
				OllamaBaseURL:  k.OllamaBaseURL,
				OllamaModel:    k.OllamaModel,
			}).
				WithGoogle(genkeys.Or(k.Google, cfg.Google), genkeys.Or(k.GoogleBaseURL, cfg.GoogleBaseURL), genkeys.Or(k.GoogleModel, cfg.GoogleModel)).
				// Texto pela CLI do host (conta de ASSINATURA, sem crédito por chamada) — é a
				// linha PRIMÁRIA desde 2026-08-03, à frente do agregador. Ordem efetiva:
				// cli-bridge → Google AI Studio → MiniMax M2.7. Bridge desligado = cai pro Google/MiniMax.
				WithCliBridge(cfg.CliBridgeURL, cfg.CliBridgeToken, cfg.CliTextCLI, cfg.CliTextFastCLI).
				WithCliBridgeMac(cfg.CliBridgeMacURL, cfg.CliBridgeMacToken),
			rerank.New(cfg.Jina),
			image.New(semMinimax).
				WithMagnific(genkeys.Or(k.Magnific, cfg.Magnific)).           // Magnific (API HTTP): t2i/i2i + upscale/edição
				WithGoogle(genkeys.Or(k.Google, cfg.Google)).                 // Google (Gemini / Nano Banana / Imagen)
				WithHiggsfield(genkeys.Or(k.Higgsfield, cfg.Higgsfield)).     // Higgsfield (API REST): t2i/i2i
				WithKie(genkeys.Or(k.Kie, cfg.Kie)).                          // KIE.ai (agregador multi-modal)
				WithCliBridge(cfg.CliBridgeURL, cfg.CliBridgeToken).          // CLIs no host (sidecar opcional)
				WithCliBridgeMac(cfg.CliBridgeMacURL, cfg.CliBridgeMacToken). // 2º sidecar opcional (adapter prefixado)
				WithComfy(cfg.ComfyURL),                                      // servidor ComfyUI configurável — vazio = desligado, erro claro em runtime
			video.New(genkeys.Or(k.Google, cfg.Google)).
				WithMinimax(semMinimax, k.MinimaxBaseURL).                // Hailuo direto (conta pré-paga) p/ GIF/vídeo
				WithComfy(cfg.ComfyURL).                                  // prévia de movimento via ComfyUI — mesmo servidor da imagem
				WithMagnific(genkeys.Or(k.Magnific, cfg.Magnific)).       // Magnific: clipe + fala sincronizada (OmniHuman)
				WithHeygen(genkeys.Or(k.Heygen, cfg.Heygen)).             // HeyGen: cena (heygen-video-1) + fala sincronizada
				WithHiggsfield(genkeys.Or(k.Higgsfield, cfg.Higgsfield)). // Higgsfield (API REST): t2v/i2v
				WithKie(genkeys.Or(k.Kie, cfg.Kie)).                      // KIE.ai: agregador de vídeo (Seedance, Kling, Wan, Hailuo)
				WithCliBridge(cfg.CliBridgeURL, cfg.CliBridgeToken).      // vídeo via CLI no host (mesmo sidecar da imagem)
				WithCliBridgeMac(cfg.CliBridgeMacURL, cfg.CliBridgeMacToken),
			speech.New(genkeys.Or(k.Elevenlabs, cfg.Elevenlabs)).
				WithCliBridge(cfg.CliBridgeURL, cfg.CliBridgeToken). // narração via CLI no host (mesmo sidecar de imagem/vídeo)
				WithCliBridgeMac(cfg.CliBridgeMacURL, cfg.CliBridgeMacToken).
				WithMinimax(semMinimax, k.MinimaxBaseURL).    // 🔁 reserva de voz do PREVIEW (ver SynthesizeSpeech)
				WithGoogle(genkeys.Or(k.Google, cfg.Google)). // 🎙️ Google Gemini TTS (baixo custo / documentários)
				WithHeygen(genkeys.Or(k.Heygen, cfg.Heygen)), // 🎙️ HeyGen Voice 1 (mesma chave do avatar)
			music.New(semMinimax, k.MinimaxBaseURL).
				WithComfy(cfg.ComfyURL).                                  // 🎵 música local gratuita (YuE2 3B INT8) via ComfyUI
				WithCliBridge(cfg.CliBridgeURL, cfg.CliBridgeToken).      // 🎵 música pela assinatura do mmx (sem música desde o mmx 1.0.31)
				WithGoogle(genkeys.Or(k.Google, cfg.Google)).             // 🎵 música na nuvem pelo Lyria (2026-12-11; o KIE saiu da música)
				WithElevenLabs(genkeys.Or(k.Elevenlabs, cfg.Elevenlabs)), // 🎵 Eleven Music v2.5: canta a letra do cliente (mesma chave da narração)
			media.New(cfg.FFmpegURL, cfg.FFmpegToken),
			motion.New(cfg.RunningHub),                                                   // motion transfer via RunningHub (workflow curado; chave via env)
			mesh.New(cfg.ComfyURL).WithMLX(cfg.MLX3DURL).WithNuvem(cfg.Tripo, cfg.Meshy), // 🧊 malha 3D: ComfyUI (Hunyuan3D) ou sidecar MLX opcional (MLX_3D_URL)
		)
	}
	apiSrv := api.New(build, cfg.AdminToken)
	// Boot-fetch: puxa as chaves geridas no console (override do .env) assim que o console subir.
	go apiSrv.SyncFromConsole(cfg.ConsoleURL)

	addr := ":" + cfg.Port
	// Timeouts explícitos (AUD-011, CWE-400): sem eles um cliente lento/malicioso prende
	// conexões e cabeçalhos abertos indefinidamente (Slowloris). ReadHeaderTimeout e
	// ReadTimeout cortam a leitura da requisição; IdleTimeout recicla keep-alive ocioso.
	// WriteTimeout fica DESABILITADO (0): a geração de mídia é longa (ffmpeg até ~600s,
	// speech 300s, deepsearch 240s) e um teto de escrita cortaria a resposta no meio.
	srv := &http.Server{
		Addr:              addr,
		Handler:           apiSrv.Routes(),
		ReadHeaderTimeout: 10 * time.Second,
		ReadTimeout:       60 * time.Second,
		WriteTimeout:      0, // desabilitado de propósito — gerações longas (ver acima)
		IdleTimeout:       120 * time.Second,
		MaxHeaderBytes:    1 << 20, // 1MB de cabeçalhos
	}
	log.Printf("reachyn-engine ouvindo em %s", addr)
	if err := srv.ListenAndServe(); err != nil {
		log.Fatal(err)
	}
}
