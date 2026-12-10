package image

import (
	"bytes"
	"encoding/base64"
	"image"
	"image/jpeg"
	_ "image/png" // registra o decodificador de PNG para image.Decode
	"strings"
)

// Limites da imagem que vai para a leitura. Keyframe gerado sai com ~2,8 MB e 2K de lado; nesse
// tamanho o provedor devolve resposta VAZIA (conferido em produção em 2026-12-07 com dois
// keyframes reais; os mesmos pedidos com fotos de ~90 KB responderam). Leitura não precisa de
// mais que isto para descrever cena, câmera ou personagem.
const (
	visaoLadoMax  = 1280
	visaoBytesMax = 400 << 10
)

// reduzirDataURL — devolve o data URL com a imagem reduzida para caber nos limites da leitura.
// Qualquer coisa que não dê para tratar (não é data URL base64, formato que a biblioteca padrão
// não decodifica, como WebP) volta intacta: a leitura segue como antes, sem piorar.
func reduzirDataURL(u string) string {
	const marca = ";base64,"
	i := strings.Index(u, marca)
	if !strings.HasPrefix(u, "data:image/") || i < 0 {
		return u
	}
	bruto, err := base64.StdEncoding.DecodeString(u[i+len(marca):])
	if err != nil || len(bruto) <= visaoBytesMax {
		return u
	}
	menor := reduzirImagem(bruto)
	if menor == nil {
		return u
	}

	return "data:image/jpeg;base64," + base64.StdEncoding.EncodeToString(menor)
}

// reduzirImagem — decodifica, encolhe para visaoLadoMax no maior lado (média por bloco, que não
// serrilha ao reduzir) e regrava em JPEG. nil quando o formato não é suportado.
func reduzirImagem(bruto []byte) []byte {
	src, _, err := image.Decode(bytes.NewReader(bruto))
	if err != nil {
		return nil
	}
	b := src.Bounds()
	lw, lh := b.Dx(), b.Dy()
	if lw <= 0 || lh <= 0 {
		return nil
	}
	nw, nh := lw, lh
	if maior := max(lw, lh); maior > visaoLadoMax {
		nw = max(1, lw*visaoLadoMax/maior)
		nh = max(1, lh*visaoLadoMax/maior)
	}

	dst := image.NewRGBA(image.Rect(0, 0, nw, nh))
	for y := 0; y < nh; y++ {
		y0, y1 := b.Min.Y+y*lh/nh, b.Min.Y+(y+1)*lh/nh
		if y1 <= y0 {
			y1 = y0 + 1
		}
		for x := 0; x < nw; x++ {
			x0, x1 := b.Min.X+x*lw/nw, b.Min.X+(x+1)*lw/nw
			if x1 <= x0 {
				x1 = x0 + 1
			}
			var r, g, bl, n uint32
			for yy := y0; yy < y1; yy++ {
				for xx := x0; xx < x1; xx++ {
					cr, cg, cb, _ := src.At(xx, yy).RGBA()
					r, g, bl, n = r+cr>>8, g+cg>>8, bl+cb>>8, n+1
				}
			}
			o := dst.PixOffset(x, y)
			dst.Pix[o], dst.Pix[o+1], dst.Pix[o+2], dst.Pix[o+3] = uint8(r/n), uint8(g/n), uint8(bl/n), 255
		}
	}

	var out bytes.Buffer
	if err := jpeg.Encode(&out, dst, &jpeg.Options{Quality: 85}); err != nil {
		return nil
	}

	return out.Bytes()
}
