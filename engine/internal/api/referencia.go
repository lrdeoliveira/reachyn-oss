package api

import (
	"net/http"

	"github.com/redfoxcode/reachyn/engine/internal/content"
)

// videoReferencia — POST /v1/video/referencia → {"url": <mp4 durável>}.
func (s *Server) videoReferencia(w http.ResponseWriter, r *http.Request) {
	var in content.VideoReferenciaReq
	if !decode(w, r, &in) {
		return
	}
	url, err := s.svc().GenerateVideoReferencia(r.Context(), in)
	if err != nil {
		writeErr(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]string{"url": url})
}
