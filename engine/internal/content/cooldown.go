package content

import (
	"fmt"
	"strings"
	"sync"
	"time"
)

const defaultTextCooldown = 15 * time.Minute

// textCooldown implementa um circuit-breaker thread-safe por provedor primário de texto.
// Quando a primária falha por limite/cota (ex.: limite de 5h da CLI ou HTTP 429),
// abre uma janela de pausa para pular direto à reserva sem acumular latência/502.
type textCooldown struct {
	mu       sync.Mutex
	until    map[string]time.Time
	duration time.Duration
	now      func() time.Time
}

func (c *textCooldown) currentTime() time.Time {
	if c.now != nil {
		return c.now()
	}
	return time.Now()
}

func (c *textCooldown) cooldownDuration() time.Duration {
	if c.duration > 0 {
		return c.duration
	}
	return defaultTextCooldown
}

// inCooldown informa se o provedor ainda está em pausa (now < until).
func (c *textCooldown) inCooldown(provider string) bool {
	if provider == "" {
		return false
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	until, ok := c.until[provider]
	if !ok {
		return false
	}
	return c.currentTime().Before(until)
}

// trip registra o cooldown para o provedor e devolve (true, duracao) apenas na entrada em pausa
// (evita repetir o log quando múltiplas goroutines recebem erro de cota em paralelo).
func (c *textCooldown) trip(provider string) (bool, time.Duration) {
	if provider == "" {
		return false, 0
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	now := c.currentTime()
	dur := c.cooldownDuration()
	if prev, ok := c.until[provider]; ok && now.Before(prev) {
		return false, dur
	}
	if c.until == nil {
		c.until = make(map[string]time.Time)
	}
	c.until[provider] = now.Add(dur)
	return true, dur
}

// clear remove o registro de cooldown quando a primária volta a responder com sucesso.
func (c *textCooldown) clear(provider string) {
	if provider == "" {
		return
	}
	c.mu.Lock()
	defer c.mu.Unlock()
	delete(c.until, provider)
}

var quotaErrorPatterns = []string{
	"5-hour limit",
	"rate_limit",
	"rate limit",
	"quota",
	"too many requests",
	"429",
}

// isQuotaOrRateLimitErr identifica erros de limite/cota que devem pausar a primária.
// Erros transitórios comuns (ex.: 500 genérico, timeout de rede) retornam false.
func isQuotaOrRateLimitErr(err error) bool {
	if err == nil {
		return false
	}
	msg := strings.ToLower(err.Error())
	for _, p := range quotaErrorPatterns {
		if strings.Contains(msg, p) {
			return true
		}
	}
	return false
}

func formatCooldownDuration(d time.Duration) string {
	if d >= time.Minute && d%time.Minute == 0 {
		return fmt.Sprintf("%dm", d/time.Minute)
	}
	return d.String()
}
