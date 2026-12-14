package content

import (
	"context"
	"errors"
	"sync"
	"testing"

	"github.com/redfoxcode/reachyn/engine/internal/media"
	"github.com/redfoxcode/reachyn/engine/internal/provider/escuta"
)

type escutaFalsa struct {
	respostas []escuta.Resultado
	erro      error
	chamadas  int
}

func (e *escutaFalsa) Conferir(_ context.Context, _, _, _ string) (escuta.Resultado, error) {
	e.chamadas++
	if e.erro != nil {
		return escuta.Resultado{}, e.erro
	}
	r := e.respostas[0]
	if len(e.respostas) > 1 {
		e.respostas = e.respostas[1:]
	}
	return r, nil
}

func comEscuta(t *testing.T, c conferidorVoz) {
	t.Helper()
	conferidorOnce = sync.Once{}
	conferidor = c
	conferidorOnce.Do(func() {}) // trava o valor de teste (não lê o env)
	t.Cleanup(func() { conferidorOnce = sync.Once{}; conferidor = nil })
}

func gerador(n *int) func() (string, []media.Word, error) {
	return func() (string, []media.Word, error) {
		*n++
		return "https://s3/voz-" + string(rune('0'+*n)) + ".mp3", nil, nil
	}
}

func TestNarracaoAprovadaSaiDePrimeira(t *testing.T) {
	e := &escutaFalsa{respostas: []escuta.Resultado{{Ok: true, Nota: 1}}}
	comEscuta(t, e)
	n := 0
	url, _, conf, err := (&Service{}).narracaoConferida(context.Background(), "olá a todos aqui", "pt-BR", gerador(&n))
	if err != nil || n != 1 || url != "https://s3/voz-1.mp3" || conf == nil || !conf.Ok || conf.Tentativas != 1 {
		t.Fatalf("url=%s n=%d conf=%+v err=%v", url, n, conf, err)
	}
}

func TestNarracaoReprovadaGeraDeNovo(t *testing.T) {
	e := &escutaFalsa{respostas: []escuta.Resultado{{Ok: false, Motivo: "trecho em en aos 4.4s"}, {Ok: true, Nota: 0.95}}}
	comEscuta(t, e)
	n := 0
	url, _, conf, _ := (&Service{}).narracaoConferida(context.Background(), "texto", "pt-BR", gerador(&n))
	if n != 2 || url != "https://s3/voz-2.mp3" || !conf.Ok || conf.Tentativas != 2 {
		t.Fatalf("url=%s n=%d conf=%+v", url, n, conf)
	}
}

func TestNarracaoReprovadaDuasVezesSaiComAviso(t *testing.T) {
	e := &escutaFalsa{respostas: []escuta.Resultado{{Ok: false, Motivo: "idioma: esperado pt, ouvido en"}}}
	comEscuta(t, e)
	n := 0
	_, _, conf, err := (&Service{}).narracaoConferida(context.Background(), "texto", "pt-BR", gerador(&n))
	if err != nil || n != 2 || conf.Ok || conf.Motivo == "" {
		t.Fatalf("n=%d conf=%+v err=%v", n, conf, err)
	}
}

func TestEscutaForaDoArNaoDerrubaNarracao(t *testing.T) {
	comEscuta(t, &escutaFalsa{erro: errors.New("connection refused")})
	n := 0
	url, _, conf, err := (&Service{}).narracaoConferida(context.Background(), "texto", "pt-BR", gerador(&n))
	if err != nil || url == "" || conf != nil || n != 1 {
		t.Fatalf("url=%s conf=%+v err=%v", url, conf, err)
	}
}

func TestSemConferenciaPulaAEscuta(t *testing.T) {
	e := &escutaFalsa{respostas: []escuta.Resultado{{Ok: false}}}
	comEscuta(t, e)
	n := 0
	_, _, conf, _ := (&Service{}).narracaoConferida(SemConferencia(context.Background()), "texto", "pt-BR", gerador(&n))
	if e.chamadas != 0 || conf != nil || n != 1 {
		t.Fatalf("chamadas=%d conf=%+v", e.chamadas, conf)
	}
}
