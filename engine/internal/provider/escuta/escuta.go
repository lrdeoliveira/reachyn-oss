// Package escuta — cliente do escuta-service: o Whisper confere se a narração gerada diz o que o
// roteiro manda (idioma, trecho cortado, palavra trocada). Sem ESCUTA_URL/ESCUTA_TOKEN o cliente
// é nil e nada é conferido — degradar, nunca travar a narração.
package escuta

import (
	"bytes"
	"context"
	"encoding/json"
	"fmt"
	"net/http"
	"os"
	"strings"
	"time"
)

type Resultado struct {
	Ok     bool    `json:"ok"`
	Nota   float64 `json:"nota"`
	Motivo string  `json:"motivo"`
	Idioma string  `json:"idioma"`
	Ouvido string  `json:"ouvido"`
}

type Client struct {
	base, token string
	http        *http.Client
}

// FromEnv — ESCUTA_URL + ESCUTA_TOKEN; qualquer um vazio = nil (conferência desligada).
func FromEnv() *Client {
	base := strings.TrimRight(strings.TrimSpace(os.Getenv("ESCUTA_URL")), "/")
	tok := strings.TrimSpace(os.Getenv("ESCUTA_TOKEN"))
	if base == "" || tok == "" {
		return nil
	}
	return New(base, tok)
}

// Prazo é quanto o engine espera pela conferência. O serviço desiste ANTES (ESCUTA_PRAZO_S, 75 s),
// para não gastar CPU numa resposta que o engine já não espera; o cliente ainda avisa o prazo no
// pedido (`prazo_s`) para o serviço se alinhar mesmo se ESCUTA_PRAZO_S for configurado acima disso.
const Prazo = 90 * time.Second

// margemDoServico é quanto o serviço deve terminar antes de o cliente desistir.
const margemDoServico = 10 * time.Second

func New(base, token string) *Client {
	// Fala de 1 min leva ~10 s no CPU da VPS; o teto cobre uma espera curta por vaga + a transcrição.
	return &Client{base: base, token: token, http: &http.Client{Timeout: Prazo}}
}

func (c *Client) Conferir(ctx context.Context, audioURL, texto, idioma string) (Resultado, error) {
	body, _ := json.Marshal(map[string]any{"audio_url": audioURL, "texto": texto, "idioma": idioma,
		"prazo_s": int((Prazo - margemDoServico).Seconds())})
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.base+"/conferir", bytes.NewReader(body))
	if err != nil {
		return Resultado{}, err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("X-Service-Token", c.token)
	resp, err := c.http.Do(req)
	if err != nil {
		return Resultado{}, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return Resultado{}, fmt.Errorf("escuta HTTP %d", resp.StatusCode)
	}
	var r Resultado
	if err := json.NewDecoder(resp.Body).Decode(&r); err != nil {
		return Resultado{}, err
	}
	return r, nil
}
