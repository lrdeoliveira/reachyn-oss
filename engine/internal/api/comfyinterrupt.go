package api

import (
	"bytes"
	"context"
	"net/http"
	"os"
	"strings"
	"time"
)

// POST /v1/comfy/interrupt — para o que estiver rodando e esvazia a fila do servidor ComfyUI
// configurado (COMFY_URL). É o "cancelar" da Central de tarefas: sem isto o pedido cancelado
// continuava ocupando o servidor por até 20 min e segurava um worker junto.
// Só o operador chega aqui (o console restringe): o servidor de GPU não é dividido entre clientes.
func (s *Server) comfyInterrupt(w http.ResponseWriter, r *http.Request) {
	ctx, cancel := context.WithTimeout(r.Context(), 12*time.Second)
	defer cancel()
	out := map[string]bool{}
	cl := &http.Client{Timeout: 6 * time.Second}
	for nome, env := range map[string]string{"comfy": "COMFY_URL"} {
		base := strings.TrimRight(os.Getenv(env), "/")
		if base == "" {
			continue
		}
		ok := true
		// Primeiro a fila (senão o próximo pedido pendente começa assim que o atual para).
		for _, p := range [][2]string{{"/queue", `{"clear":true}`}, {"/interrupt", `{}`}} {
			req, err := http.NewRequestWithContext(ctx, http.MethodPost, base+p[0], bytes.NewReader([]byte(p[1])))
			if err != nil {
				ok = false
				continue
			}
			req.Header.Set("Content-Type", "application/json")
			res, err := cl.Do(req)
			if err != nil {
				ok = false
				continue
			}
			res.Body.Close()
			if res.StatusCode >= 300 {
				ok = false
			}
		}
		out[nome] = ok
	}
	writeJSON(w, http.StatusOK, map[string]any{"ok": true, "maquinas": out})
}
