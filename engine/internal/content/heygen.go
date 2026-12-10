package content

import (
	"context"
	"log"
	"strings"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
	"github.com/redfoxcode/reachyn/engine/internal/provider/video"
)

// HeygenListAvatars retorna o catálogo de apresentadores disponíveis.
func (s *Service) HeygenListAvatars(ctx context.Context, limit int) ([]video.HeygenAvatar, error) {
	if s.video == nil || !s.video.HasHeygen() {
		return nil, gerr.Configf("apresentador: serviço não configurado")
	}
	return s.video.HeygenListAvatars(ctx, limit)
}

// HeygenListVoices retorna o catálogo de vozes disponíveis para apresentadores.
func (s *Service) HeygenListVoices(ctx context.Context, limit int) ([]video.HeygenVoice, error) {
	if s.video == nil || !s.video.HasHeygen() {
		return nil, gerr.Configf("apresentador: serviço não configurado")
	}
	return s.video.HeygenListVoices(ctx, limit)
}

// HeygenTranslationLanguages retorna os idiomas de dublagem disponíveis no plano atual.
func (s *Service) HeygenTranslationLanguages(ctx context.Context) ([]string, error) {
	if s.video == nil || !s.video.HasHeygen() {
		return nil, gerr.Configf("dublagem: serviço não configurado")
	}
	return s.video.HeygenTranslationLanguages(ctx)
}

// HeygenGenerateAvatar gera um vídeo de apresentador (avatar ou imagem falante) e persiste o MP4 no S3.
func (s *Service) HeygenGenerateAvatar(ctx context.Context, req video.HeygenAvatarReq) (string, error) {
	if s.video == nil || !s.video.HasHeygen() {
		return "", gerr.Configf("apresentador: serviço não configurado")
	}
	if strings.TrimSpace(req.AvatarID) == "" && strings.TrimSpace(req.ImageURL) == "" {
		return "", gerr.Configf("apresentador: informe um avatar ou uma imagem")
	}
	if strings.TrimSpace(req.AudioURL) == "" && strings.TrimSpace(req.Script) == "" {
		return "", gerr.Configf("apresentador: informe o roteiro ou um áudio")
	}

	// O motor confere o tipo real da imagem contra o declarado: normaliza antes de enviar.
	if s.media != nil && strings.TrimSpace(req.AvatarID) == "" {
		req.ImageURL = s.media.NormalizeImage(ctx, req.ImageURL)
	}
	url, err := s.video.HeygenGenerateAvatar(ctx, req)
	if err != nil {
		log.Printf("apresentador: geração falhou: %v", err)
		return "", err
	}
	if s.media != nil {
		url = s.media.Persist(ctx, url, "avatar", "mp4")
	}
	return url, nil
}

// HeygenTranslateVideo dubla/traduz um vídeo e persiste o MP4 e as legendas (SRT/VTT) resultantes no S3.
func (s *Service) HeygenTranslateVideo(ctx context.Context, req video.HeygenTranslateReq) (video.HeygenTranslateResult, error) {
	if s.video == nil || !s.video.HasHeygen() {
		return video.HeygenTranslateResult{}, gerr.Configf("dublagem: serviço não configurado")
	}
	if strings.TrimSpace(req.VideoURL) == "" {
		return video.HeygenTranslateResult{}, gerr.Configf("dublagem: vídeo de origem é obrigatório")
	}
	if strings.TrimSpace(req.OutputLanguage) == "" {
		return video.HeygenTranslateResult{}, gerr.Configf("dublagem: idioma de destino é obrigatório")
	}

	res, err := s.video.HeygenTranslateVideo(ctx, req)
	if err != nil {
		log.Printf("dublagem: tradução falhou: %v", err)
		return video.HeygenTranslateResult{}, err
	}
	if s.media != nil {
		res.VideoURL = s.media.Persist(ctx, res.VideoURL, "dub", "mp4")
		if strings.TrimSpace(res.SrtURL) != "" {
			res.SrtURL = s.media.Persist(ctx, res.SrtURL, "dub", "srt")
		}
		if strings.TrimSpace(res.VttURL) != "" {
			res.VttURL = s.media.Persist(ctx, res.VttURL, "dub", "vtt")
		}
	}
	return res, nil
}
