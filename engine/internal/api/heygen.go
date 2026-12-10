package api

import (
	"net/http"
	"strconv"

	"github.com/redfoxcode/reachyn/engine/internal/provider/video"
)

func (s *Server) heygenAvatars(w http.ResponseWriter, r *http.Request) {
	limit := 50
	if raw := r.URL.Query().Get("limit"); raw != "" {
		if n, err := strconv.Atoi(raw); err == nil && n > 0 {
			limit = n
		}
	}
	avatars, err := s.svc().HeygenListAvatars(r.Context(), limit)
	if err != nil {
		writeErr(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"avatars": avatars})
}

func (s *Server) heygenVoices(w http.ResponseWriter, r *http.Request) {
	limit := 50
	if raw := r.URL.Query().Get("limit"); raw != "" {
		if n, err := strconv.Atoi(raw); err == nil && n > 0 {
			limit = n
		}
	}
	voices, err := s.svc().HeygenListVoices(r.Context(), limit)
	if err != nil {
		writeErr(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"voices": voices})
}

func (s *Server) heygenTranslationLanguages(w http.ResponseWriter, r *http.Request) {
	langs, err := s.svc().HeygenTranslationLanguages(r.Context())
	if err != nil {
		writeErr(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{"languages": langs})
}

func (s *Server) heygenAvatar(w http.ResponseWriter, r *http.Request) {
	var in video.HeygenAvatarReq
	if !decode(w, r, &in) {
		return
	}
	url, err := s.svc().HeygenGenerateAvatar(r.Context(), in)
	if err != nil {
		writeErr(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]string{"url": url})
}

func (s *Server) heygenTranslate(w http.ResponseWriter, r *http.Request) {
	var in video.HeygenTranslateReq
	if !decode(w, r, &in) {
		return
	}
	res, err := s.svc().HeygenTranslateVideo(r.Context(), in)
	if err != nil {
		writeErr(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]string{
		"url":    res.VideoURL,
		"srtUrl": res.SrtURL,
		"vttUrl": res.VttURL,
	})
}
