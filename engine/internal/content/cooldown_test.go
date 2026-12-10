package content

import (
	"bytes"
	"context"
	"errors"
	"log"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"
)

func TestGenTextOrderedNormal(t *testing.T) {
	var primaryCalls, fallbackCalls atomic.Int32
	s := &Service{
		textCooldown: textCooldown{
			until:    make(map[string]time.Time),
			duration: 15 * time.Minute,
			now:      time.Now,
		},
		textGenFn: func(_ context.Context, provider, _, _ string, _ int, _ bool, _, _ string) (string, error) {
			if provider == "cli-bridge" {
				primaryCalls.Add(1)
				return "texto da primária", nil
			}
			fallbackCalls.Add(1)
			return "texto da reserva", nil
		},
	}

	ctx, usouReserva := ComMarcadorDeReserva(context.Background())
	got, err := s.genTextOrdered(ctx, GenLine{Primary: "cli-bridge", Fallback: "google"}, "sys", "user", 500, false, "")
	if err != nil {
		t.Fatalf("erro inesperado: %v", err)
	}
	if got != "texto da primária" {
		t.Fatalf("resultado = %q, queria %q", got, "texto da primária")
	}
	if primaryCalls.Load() != 1 || fallbackCalls.Load() != 0 {
		t.Fatalf("chamadas primary=%d fallback=%d, queria 1 e 0", primaryCalls.Load(), fallbackCalls.Load())
	}
	if usouReserva.Load() {
		t.Fatal("não deveria marcar reserva quando primária responde OK")
	}
}

func TestGenTextOrderedCooldownOn5HourLimitAndRecovery(t *testing.T) {
	now := time.Date(2026, 12, 10, 15, 0, 0, 0, time.UTC)
	var primaryCalls, fallbackCalls atomic.Int32
	primaryShouldFail := true

	s := &Service{
		textCooldown: textCooldown{
			until:    make(map[string]time.Time),
			duration: 15 * time.Minute,
			now:      func() time.Time { return now },
		},
		textGenFn: func(_ context.Context, provider, _, _ string, _ int, _ bool, _, _ string) (string, error) {
			if provider == "cli-bridge" {
				primaryCalls.Add(1)
				if primaryShouldFail {
					return "", errors.New("texto: primária http 502: texto falhou: You've hit your 5-hour limit · resets 6pm (America/Sao_Paulo)")
				}
				return "primária recuperada", nil
			}
			fallbackCalls.Add(1)
			return "texto da reserva", nil
		},
	}

	var logBuf bytes.Buffer
	origOut := log.Writer()
	log.SetOutput(&logBuf)
	defer log.SetOutput(origOut)

	ln := GenLine{Primary: "cli-bridge", Fallback: "google"}

	// 1ª chamada: primária falha com 5-hour limit → ativa cooldown e cai na reserva.
	ctx1, res1 := ComMarcadorDeReserva(context.Background())
	got1, err := s.genTextOrdered(ctx1, ln, "sys", "user", 500, false, "")
	if err != nil || got1 != "texto da reserva" {
		t.Fatalf("1ª chamada: got=%q err=%v", got1, err)
	}
	if primaryCalls.Load() != 1 || fallbackCalls.Load() != 1 {
		t.Fatalf("após 1ª chamada: primary=%d fallback=%d, queria 1 e 1", primaryCalls.Load(), fallbackCalls.Load())
	}
	if !res1.Load() {
		t.Fatal("1ª chamada deveria marcar reserva")
	}
	wantLog := `texto: primária "cli-bridge" em pausa por 15m (limite de cota) → usando reserva`
	if !strings.Contains(logBuf.String(), wantLog) {
		t.Fatalf("log esperado %q não encontrado em:\n%s", wantLog, logBuf.String())
	}

	// 2ª chamada (5 min depois, dentro do cooldown): pula a primária e vai direto à reserva.
	now = now.Add(5 * time.Minute)
	ctx2, res2 := ComMarcadorDeReserva(context.Background())
	got2, err := s.genTextOrdered(ctx2, ln, "sys", "user", 500, false, "")
	if err != nil || got2 != "texto da reserva" {
		t.Fatalf("2ª chamada: got=%q err=%v", got2, err)
	}
	if primaryCalls.Load() != 1 || fallbackCalls.Load() != 2 {
		t.Fatalf("após 2ª chamada (em cooldown): primary=%d fallback=%d, queria 1 e 2", primaryCalls.Load(), fallbackCalls.Load())
	}
	if !res2.Load() {
		t.Fatal("2ª chamada em cooldown deveria marcar reserva")
	}
	if count := strings.Count(logBuf.String(), wantLog); count != 1 {
		t.Fatalf("log de pausa deveria aparecer 1 vez, apareceu %d", count)
	}

	// 3ª chamada (15 min após ativação, cooldown expirado): primária volta a ser chamada e limpa o cooldown.
	now = now.Add(10 * time.Minute)
	primaryShouldFail = false
	ctx3, res3 := ComMarcadorDeReserva(context.Background())
	got3, err := s.genTextOrdered(ctx3, ln, "sys", "user", 500, false, "")
	if err != nil || got3 != "primária recuperada" {
		t.Fatalf("3ª chamada: got=%q err=%v", got3, err)
	}
	if primaryCalls.Load() != 2 || fallbackCalls.Load() != 2 {
		t.Fatalf("após 3ª chamada (recuperada): primary=%d fallback=%d, queria 2 e 2", primaryCalls.Load(), fallbackCalls.Load())
	}
	if res3.Load() {
		t.Fatal("3ª chamada recuperada não deveria marcar reserva")
	}
	if s.textCooldown.inCooldown("cli-bridge") {
		t.Fatal("cooldown deveria ter sido limpo após sucesso da primária")
	}
}

func TestGenTextOrderedTransientErrorDoesNotTripCooldown(t *testing.T) {
	now := time.Date(2026, 12, 10, 15, 0, 0, 0, time.UTC)
	var primaryCalls, fallbackCalls atomic.Int32

	s := &Service{
		textCooldown: textCooldown{
			until:    make(map[string]time.Time),
			duration: 15 * time.Minute,
			now:      func() time.Time { return now },
		},
		textGenFn: func(_ context.Context, provider, _, _ string, _ int, _ bool, _, _ string) (string, error) {
			if provider == "cli-bridge" {
				if primaryCalls.Add(1) == 1 {
					return "", errors.New("texto: primária http 500: internal server error")
				}
				return "primária ok na segunda tentativa", nil
			}
			fallbackCalls.Add(1)
			return "texto da reserva", nil
		},
	}

	ln := GenLine{Primary: "cli-bridge", Fallback: "google"}

	// 1ª chamada: erro 500 genérico → usa reserva, mas NÃO ativa cooldown.
	got1, err := s.genTextOrdered(context.Background(), ln, "sys", "user", 500, false, "")
	if err != nil || got1 != "texto da reserva" {
		t.Fatalf("1ª chamada: got=%q err=%v", got1, err)
	}
	if s.textCooldown.inCooldown("cli-bridge") {
		t.Fatal("erro 500 genérico não deve ativar cooldown")
	}

	// 2ª chamada imediata: primária volta a ser tentada normalmente.
	got2, err := s.genTextOrdered(context.Background(), ln, "sys", "user", 500, false, "")
	if err != nil || got2 != "primária ok na segunda tentativa" {
		t.Fatalf("2ª chamada: got=%q err=%v", got2, err)
	}
	if primaryCalls.Load() != 2 || fallbackCalls.Load() != 1 {
		t.Fatalf("chamadas primary=%d fallback=%d, queria 2 e 1", primaryCalls.Load(), fallbackCalls.Load())
	}
}

func TestIsQuotaOrRateLimitErr(t *testing.T) {
	casos := []struct {
		err  error
		want bool
	}{
		{nil, false},
		{errors.New("texto: primária http 502: texto falhou: You've hit your 5-hour limit · resets 6pm"), true},
		{errors.New("ERROR: RATE_LIMIT exceeded"), true},
		{errors.New("Rate Limit reached for model"), true},
		{errors.New("insufficient QUOTA on account"), true},
		{errors.New("Too Many Requests"), true},
		{errors.New("texto: primária http 429: slow down"), true},
		{errors.New("texto: primária http 500: internal server error"), false},
		{errors.New("context deadline exceeded"), false},
		{errors.New("connection refused"), false},
	}
	for _, c := range casos {
		if got := isQuotaOrRateLimitErr(c.err); got != c.want {
			t.Errorf("isQuotaOrRateLimitErr(%v) = %t, queria %t", c.err, got, c.want)
		}
	}
}

func TestTextCooldownConcurrentSafety(t *testing.T) {
	cd := &textCooldown{
		until:    make(map[string]time.Time),
		duration: 15 * time.Minute,
		now:      time.Now,
	}
	var activated atomic.Int32
	var wg sync.WaitGroup
	for range 32 {
		wg.Add(1)
		go func() {
			defer wg.Done()
			if ok, _ := cd.trip("cli-bridge"); ok {
				activated.Add(1)
			}
			_ = cd.inCooldown("cli-bridge")
		}()
	}
	wg.Wait()
	if activated.Load() != 1 {
		t.Fatalf("trip concorrente ativou %d vezes, queria exatamente 1", activated.Load())
	}
	cd.clear("cli-bridge")
	if cd.inCooldown("cli-bridge") {
		t.Fatal("deveria estar limpo após clear")
	}
}
