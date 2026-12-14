package content

import (
	"context"
	"log"
	"strings"
	"sync"

	"github.com/redfoxcode/reachyn/engine/internal/media"
	"github.com/redfoxcode/reachyn/engine/internal/provider/escuta"
)

// 👂 Conferência da narração (2026-12-12). A IA de voz às vezes lê uma frase em inglês, corta o
// fim ou troca palavra — e ninguém percebe sem ouvir. O Whisper (escuta-service) transcreve e
// compara com o texto. Reprovou → gera UMA vez de novo; reprovou de novo → entrega o áudio com o
// aviso (a decisão fica com quem pediu, que vê o motivo). Serviço fora do ar ou não configurado
// → entrega sem conferir: a conferência nunca derruba a narração.

type conferidorVoz interface {
	Conferir(ctx context.Context, audioURL, texto, idioma string) (escuta.Resultado, error)
}

var (
	conferidorOnce sync.Once
	conferidor     conferidorVoz // trocado nos testes
)

func conferidorDaVoz() conferidorVoz {
	conferidorOnce.Do(func() {
		if conferidor == nil {
			if c := escuta.FromEnv(); c != nil {
				conferidor = c
			}
		}
	})
	return conferidor
}

type conferirOff struct{}

// SemConferencia — a chamada não confere a fala (amostra de voz, prévia de pronúncia: frases de
// teste, onde a conferência só gastaria tempo e geraria falso alarme).
func SemConferencia(ctx context.Context) context.Context {
	return context.WithValue(ctx, conferirOff{}, true)
}

// Conferencia — o que voltou da escuta; nil quando não foi conferido.
type Conferencia struct {
	Ok         bool    `json:"ok"`
	Nota       float64 `json:"nota"`
	Motivo     string  `json:"motivo,omitempty"`
	Ouvido     string  `json:"ouvido,omitempty"`
	Tentativas int     `json:"tentativas"`
}

func (s *Service) conferir(ctx context.Context, url, texto, lang string) *escuta.Resultado {
	c := conferidorDaVoz()
	if c == nil || url == "" || strings.TrimSpace(texto) == "" {
		return nil
	}
	if off, _ := ctx.Value(conferirOff{}).(bool); off {
		return nil
	}
	if lang == "" {
		lang = "pt-BR"
	}
	r, err := c.Conferir(ctx, url, texto, lang)
	if err != nil {
		log.Printf("narração: conferência indisponível (%v) — entregue sem conferir", err)
		return nil
	}
	return &r
}

// narracaoConferida — roda `gerar`, confere e, se reprovar, gera mais uma vez.
func (s *Service) narracaoConferida(ctx context.Context, texto, lang string, gerar func() (string, []media.Word, error)) (string, []media.Word, *Conferencia, error) {
	url, words, err := gerar()
	if err != nil {
		return "", nil, nil, err
	}
	r := s.conferir(ctx, url, texto, lang)
	if r == nil {
		return url, words, nil, nil
	}
	if r.Ok {
		return url, words, &Conferencia{Ok: true, Nota: r.Nota, Tentativas: 1}, nil
	}
	log.Printf("narração: reprovada na conferência (%s, nota %.2f) — gerando de novo", r.Motivo, r.Nota)
	url2, words2, err2 := gerar()
	if err2 != nil {
		// A 2ª geração falhou: fica a 1ª, com o aviso do que estava errado nela.
		return url, words, &Conferencia{Ok: false, Nota: r.Nota, Motivo: r.Motivo, Ouvido: r.Ouvido, Tentativas: 1}, nil
	}
	r2 := s.conferir(ctx, url2, texto, lang)
	if r2 == nil {
		return url2, words2, nil, nil
	}
	if !r2.Ok {
		log.Printf("narração: reprovada de novo (%s, nota %.2f) — entregue com aviso", r2.Motivo, r2.Nota)
	}
	return url2, words2, &Conferencia{Ok: r2.Ok, Nota: r2.Nota, Motivo: r2.Motivo, Ouvido: r2.Ouvido, Tentativas: 2}, nil
}

// NarracaoConferida — SynthesizeSpeech com a conferência do Whisper.
func (s *Service) NarracaoConferida(ctx context.Context, text, voiceID, lang, model, format, style string) (string, *Conferencia, error) {
	url, _, conf, err := s.narracaoConferida(ctx, text, lang, func() (string, []media.Word, error) {
		u, e := s.SynthesizeSpeech(ctx, text, voiceID, lang, model, format, style)
		return u, nil, e
	})
	return url, conf, err
}

// NarracaoConferidaWords — SynthesizeSpeechWords com a conferência do Whisper.
func (s *Service) NarracaoConferidaWords(ctx context.Context, text, voiceID, lang, model, format, style string) (string, []media.Word, *Conferencia, error) {
	return s.narracaoConferida(ctx, text, lang, func() (string, []media.Word, error) {
		return s.SynthesizeSpeechWords(ctx, text, voiceID, lang, model, format, style)
	})
}
