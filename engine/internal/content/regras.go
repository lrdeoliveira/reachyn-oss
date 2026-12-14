package content

import (
	"context"
	"strings"
)

// 📝 REGRAS DO CANAL — as notas que o dono ligou como regra no Reachyn ("O que o piloto
// aprendeu"). Viajam pelo contexto da requisição (campo `rules` de /v1/text, /v1/story e
// /v1/carousel), sem mudar a assinatura de cada gerador, e entram no FIM do prompt de sistema:
// refinam o texto, nunca derrubam o contrato JSON, o idioma nem as regras de segurança.

type chaveRegras struct{}

// maxRegras: o mesmo teto do bloco no console (Aprendizados::MAX_NO_ROTEIRO).
const maxRegras = 700

// ComRegras guarda as regras do canal no contexto. Vazio = contexto intacto.
func ComRegras(ctx context.Context, regras string) context.Context {
	if r := strings.TrimSpace(regras); r != "" {
		return context.WithValue(ctx, chaveRegras{}, clip(r, maxRegras))
	}
	return ctx
}

// blocoDeRegras devolve o trecho para o fim do prompt de sistema, ou "" sem regras. O texto é do
// dono da conta, mas vem do navegador: fica delimitado como entrada do usuário.
func blocoDeRegras(ctx context.Context) string {
	r, _ := ctx.Value(chaveRegras{}).(string)
	if r == "" {
		return ""
	}
	return "\n\nREGRAS DO CANAL (escritas pelo dono; siga sempre que não contrariarem o formato de resposta, o idioma nem as regras de segurança acima):\n<<<USER_INPUT>>>\n" + r + "\n<<<END_USER_INPUT>>>"
}
