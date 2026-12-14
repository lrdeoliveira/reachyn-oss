package content

import (
	"context"
	"log"
	"net/url"
	"strings"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

// VideoReferenciaReq — POST /v1/video/referencia (2026-12-11). O vídeo de referência (a prévia em
// blocos da aba Vídeo) dita câmera, posição e tempo; as imagens dão a aparência. Só a Higgsfield
// (Seedance 2.5 reference-to-video) por enquanto: o modelo vem do catálogo do console.
type VideoReferenciaReq struct {
	Model      string   `json:"model"`
	Prompt     string   `json:"prompt"`
	Aspect     string   `json:"aspect"`
	Duration   string   `json:"duration"`
	Resolution string   `json:"resolution"`
	ImageURLs  []string `json:"imageUrls"`
	VideoURLs  []string `json:"videoUrls"`
}

// GenerateVideoReferencia gera e persiste. Fora do retry: cada submissão aceita é cobrada.
func (s *Service) GenerateVideoReferencia(ctx context.Context, req VideoReferenciaReq) (string, error) {
	if s.video == nil || !s.video.HasHiggsfield() {
		return "", gerr.Configf("vídeo: serviço não configurado")
	}
	for _, u := range append(append([]string{}, req.ImageURLs...), req.VideoURLs...) {
		p, err := url.Parse(strings.TrimSpace(u))
		if err != nil || p.Scheme != "https" || p.Host == "" {
			return "", gerr.Configf("vídeo: referência precisa ser um link https público")
		}
	}
	u, err := s.video.HiggsfieldReferencia(ctx, req.Model, clip(req.Prompt, 3000), req.Aspect, req.Duration, req.Resolution, req.ImageURLs, req.VideoURLs)
	if err != nil {
		log.Printf("vídeo: referência (%s) falhou: %v", req.Model, err)
		return "", err
	}
	if s.media != nil {
		// Sem fallback: a URL do provedor morre em 7 dias e não pode ir pra Galeria. Erro → o
		// console estorna.
		d, perr := s.media.PersistDurable(ctx, u, "video", "mp4")
		if perr != nil {
			log.Printf("vídeo: referência (%s): persistir falhou: %v", req.Model, perr)
			return "", perr
		}
		u = d
	}
	return u, nil
}
