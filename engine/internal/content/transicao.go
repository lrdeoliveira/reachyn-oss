// transicao.go — a CÂMERA do plano-sequência escrita por quem VIU os dois quadros.
//
// No plano-sequência o clipe vai do keyframe de uma cena ao da próxima (endImageUrl). O texto de
// câmera que acompanhava esse clipe vinha do roteiro (spec.movement), escrito antes de qualquer
// imagem existir: ele não sabe o que mudou de um quadro para o outro. Aqui um modelo de visão
// recebe o primeiro e o último quadro e escreve o movimento que liga os dois.
//
// Falha NÃO é fatal para quem chama: sem este texto o clipe sai com a câmera do roteiro, que é o
// comportamento anterior.
//
// White-label (#6): erros não citam o provedor.
package content

import (
	"context"
	"encoding/base64"
	"fmt"
	"strings"
	"time"
)

// transicaoPrompt — regras fixas: a câmera nunca para e nada de efeito de edição. Um fade ou um
// dissolve pedido em texto vira dois planos colados, que é exatamente o que o plano-sequência
// existe para evitar. Identidade fica de fora de propósito: quem segura rosto e figurino é a
// trava do console; duas descrições do mesmo personagem brigam entre si.
const transicaoPrompt = `You are a film camera operator. Image 1 is the FIRST frame of a shot. Image 2 is the LAST frame of the same shot.
Write the single continuous camera movement that takes the shot from image 1 to image 2 in one unbroken take.
Rules:
- 2 to 4 sentences, in English, plain prose.
- The camera never stops moving from the first frame to the last.
- Use physical camera moves only (push in, pull back, pan, tilt, orbit, crane, track, handheld drift).
- No fade, no dissolve, no wipe, no whip-pan blur, no cut, no morph.
- Say what the camera passes or reveals on the way, based only on what is visible in the two images.
- Do not describe faces, clothing or art style. Do not mention "image 1" or "image 2".
Answer with the camera description only.`

// transicaoMax — teto do texto que entra no prompt do vídeo. Os modelos de vídeo cortam prompt
// longo sem avisar, e a trava de identidade vem depois deste trecho.
const transicaoMax = 600

// TransitionPrompt — lê o quadro inicial e o final e devolve o movimento de câmera que liga os
// dois. `hint` é o que acontece na cena (opcional), para a câmera não contradizer a ação.
func (s *Service) TransitionPrompt(ctx context.Context, startURL, endURL, hint string) (string, error) {
	var imgs []string
	for _, u := range []string{startURL, endURL} {
		// INLINE (base64), nunca por link: o acervo recusa download de terceiros (ver mediadesc.go).
		data := buscarBytes(ctx, strings.TrimSpace(u))
		if len(data) == 0 {
			return "", fmt.Errorf("transição: quadro não pôde ser lido")
		}
		imgs = append(imgs, "data:"+sniffImageMime(data)+";base64,"+base64.StdEncoding.EncodeToString(data))
	}

	prompt := transicaoPrompt
	if h := strings.TrimSpace(hint); h != "" {
		if len(h) > 400 {
			h = h[:400]
		}
		prompt += "\nWhat happens in the shot (context, do not repeat it): " + h
	}

	ctx, cancel := context.WithTimeout(ctx, 90*time.Second)
	defer cancel()
	out, err := s.image.VisionDescribeMany(ctx, "", prompt, imgs)
	if err != nil {
		return "", err
	}
	texto := limparTransicao(out)
	if texto == "" {
		return "", fmt.Errorf("transição: leitura vazia")
	}

	return texto, nil
}

// transicaoProibidos — efeito de edição que o modelo às vezes escreve mesmo proibido. Uma frase
// com um destes termos é descartada inteira: "no fade" no prompt de vídeo costuma produzir fade.
var transicaoProibidos = []string{"fade", "dissolve", "wipe", "whip", "morph", "cross-cut", "crossfade", "jump cut", "cut to", "cuts to", "image 1", "image 2"}

// limparTransicao — tira aspas e marcação, descarta frase com efeito de edição e corta no teto,
// sempre em fim de frase. Devolve "" quando não sobra nada aproveitável.
func limparTransicao(bruto string) string {
	t := stripCJK(strings.TrimSpace(bruto))
	t = strings.NewReplacer("*", "", "`", "", "\n", " ", "\r", " ").Replace(t)
	t = strings.Trim(multiSpace.ReplaceAllString(t, " "), " \"'“”")

	var frases []string
	total := 0
	for _, f := range dividirFrases(t) {
		baixa := strings.ToLower(f)
		proibida := false
		for _, p := range transicaoProibidos {
			if strings.Contains(baixa, p) {
				proibida = true
				break
			}
		}
		if proibida {
			continue
		}
		if total+len(f)+1 > transicaoMax || len(frases) == 4 {
			break
		}
		frases = append(frases, f)
		total += len(f) + 1
	}
	saida := strings.Join(frases, " ")
	if len(saida) < 20 {
		return ""
	}

	return saida
}

// dividirFrases — separa em frases mantendo a pontuação final de cada uma.
func dividirFrases(t string) []string {
	var frases []string
	inicio := 0
	for i, r := range t {
		if r != '.' && r != '!' && r != '?' {
			continue
		}
		// Ponto no meio de número ("1.5x") não fecha frase.
		if i+1 < len(t) && t[i+1] != ' ' {
			continue
		}
		if f := strings.TrimSpace(t[inicio : i+1]); f != "" {
			frases = append(frases, f)
		}
		inicio = i + 1
	}
	if resto := strings.TrimSpace(t[inicio:]); resto != "" {
		frases = append(frases, resto)
	}

	return frases
}
