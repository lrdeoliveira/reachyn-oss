package api

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"os"
	"strings"
	"time"
)

// Liga, desliga e status do ComfyUI no Google Colab (botão ☁️ Colab da tela).
//
// O engine NÃO liga o Colab sozinho: quem cria e encerra a sessão é o controle
// (scripts/comfy-colab/controle.py), que roda na máquina com o comando `colab` autorizado e só
// atende quem manda o X-Control-Token. O engine apenas repassa. Sem COMFY_CONTROL_URL e
// COMFY_CONTROL_TOKEN responde "não configurado" (a tela esconde o botão) em vez de falhar.
//
//	GET  /v1/comfy/server        → {configured, reachable, service, ready, checkpoints, gpu, units, units_rate}
//	POST /v1/comfy/server/start  → liga (?gpu=L4|G4|... escolhe a placa)
//	POST /v1/comfy/server/stop   → desliga
//
// Guia: docs/COMFYUI-NO-COLAB.md.
var comfyControlHTTP = &http.Client{Timeout: 40 * time.Second}

// comfyControlGPUs — placas que podem ser pedidas pela tela. O controle tem a própria lista
// (COLAB_COMFY_GPUS) e ignora o que não estiver nela.
var comfyControlGPUs = map[string]bool{"T4": true, "L4": true, "A100": true, "H100": true, "G4": true}

func comfyControlConfigured() bool {
	return strings.TrimSpace(os.Getenv("COMFY_CONTROL_URL")) != "" && strings.TrimSpace(os.Getenv("COMFY_CONTROL_TOKEN")) != ""
}

func comfyControl(ctx context.Context, method, path string) (int, map[string]any, error) {
	base := strings.TrimRight(strings.TrimSpace(os.Getenv("COMFY_CONTROL_URL")), "/")
	req, err := http.NewRequestWithContext(ctx, method, base+path, nil)
	if err != nil {
		return 0, nil, err
	}
	req.Header.Set("X-Control-Token", strings.TrimSpace(os.Getenv("COMFY_CONTROL_TOKEN")))
	resp, err := comfyControlHTTP.Do(req)
	if err != nil {
		return 0, nil, err
	}
	defer resp.Body.Close()
	out := map[string]any{}
	raw, _ := io.ReadAll(io.LimitReader(resp.Body, 1<<16))
	_ = json.Unmarshal(raw, &out)
	return resp.StatusCode, out, nil
}

func (s *Server) comfyServerStatus(w http.ResponseWriter, r *http.Request) {
	if !comfyControlConfigured() {
		writeJSON(w, http.StatusOK, map[string]any{"configured": false, "reachable": false, "service": "unknown", "ready": false})
		return
	}
	code, body, err := comfyControl(r.Context(), http.MethodGet, "/status")
	if err != nil || code != http.StatusOK {
		// Controle fora do ar, túnel caído ou token errado: a tela mostra "sem conexão".
		writeJSON(w, http.StatusOK, map[string]any{"configured": true, "reachable": false, "service": "unknown", "ready": false})
		return
	}
	body["configured"], body["reachable"] = true, true
	writeJSON(w, http.StatusOK, body)
}

func (s *Server) comfyServerAction(w http.ResponseWriter, r *http.Request) {
	acao := r.PathValue("acao")
	if acao != "start" && acao != "stop" {
		writeJSON(w, http.StatusNotFound, map[string]string{"error": "ação desconhecida"})
		return
	}
	if !comfyControlConfigured() {
		writeJSON(w, http.StatusServiceUnavailable, map[string]string{"error": "controle do Colab não configurado"})
		return
	}
	path := "/" + acao
	if g := strings.ToUpper(strings.TrimSpace(r.URL.Query().Get("gpu"))); acao == "start" && comfyControlGPUs[g] {
		path += "?gpu=" + g
	}
	code, body, err := comfyControl(r.Context(), http.MethodPost, path)
	if err != nil {
		writeJSON(w, http.StatusBadGateway, map[string]string{"error": "controle do Colab sem conexão"})
		return
	}
	if code != http.StatusOK {
		writeJSON(w, http.StatusBadGateway, map[string]any{"error": "o controle do Colab recusou o comando", "status": code})
		return
	}
	body["configured"], body["reachable"] = true, true
	writeJSON(w, http.StatusOK, body)
}
