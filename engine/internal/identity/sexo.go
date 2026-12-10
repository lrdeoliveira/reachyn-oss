package identity

import (
	"context"
	"strings"
)

// Sexo TRAVADO do personagem, levado pelo contexto da requisição até o ponto que gera a imagem.
//
// Por que existe: a guarda antiga (SexNegative) só age por prompt NEGATIVO, e o motor das
// pranchas (H3 em modo edição) não tem negativo. Além disso o texto da prancha diz "se for fêmea
// mantenha fêmea, se for macho mantenha macho" — o detector via os dois sexos e desligava. Foi
// assim que a MEL (cadela) saiu com anatomia de macho no perfil, andando e no plano "perfil"
// (2026-12-09), com "Female Dachshund" escrito no lock.
//
// Aqui o console DIZ o sexo (campo `sex` do pedido) em vez de o engine adivinhar pelo texto, e
// quem gera confere a imagem pronta com o juiz de visão (ver content.i2iAncorado).
type chaveSexo struct{}

const (
	Femea = "female"
	Macho = "male"
)

// NormalizaSexo — aceita o que o console manda ("female"/"male", com folga para "f"/"m" e
// português); qualquer outra coisa vira "" (sem trava).
func NormalizaSexo(s string) string {
	switch strings.ToLower(strings.TrimSpace(s)) {
	case "female", "f", "femea", "fêmea", "feminino":
		return Femea
	case "male", "m", "macho", "masculino":
		return Macho
	}
	return ""
}

// ComSexo devolve um contexto que carrega o sexo travado. Valor inválido ou vazio não altera.
func ComSexo(ctx context.Context, sexo string) context.Context {
	if s := NormalizaSexo(sexo); s != "" {
		return context.WithValue(ctx, chaveSexo{}, s)
	}
	return ctx
}

// SexoTravado — "female", "male" ou "" (sem trava).
func SexoTravado(ctx context.Context) string {
	s, _ := ctx.Value(chaveSexo{}).(string)
	return s
}

// ReforcoDeSexo — frase somada ao pedido quando o juiz reprova a imagem. Descreve o que se QUER
// ver, sem nomear anatomia: os termos explícitos acionam o filtro de conteúdo dos provedores
// (derrubou o model sheet inteiro em 2026-07).
func ReforcoDeSexo(sexo string) string {
	switch sexo {
	case Femea:
		return " This animal is FEMALE (a she). Her underside is a single smooth, clean, uninterrupted line of short fur from the chest to the hind legs, with nothing hanging or protruding beneath the belly."
	case Macho:
		return " This animal is MALE (a he). Keep the natural male build of the reference."
	}
	return ""
}
