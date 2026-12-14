package higgsfield

import (
	"testing"

	"github.com/redfoxcode/reachyn/engine/internal/gerr"
)

func TestBuildVideoT2VEI2V(t *testing.T) {
	f, ok := Lookup("/Bytedance/Seedance-2.5/")
	if !ok {
		t.Fatal("lookup")
	}
	p, b, err := f.Build("cena", "9:16", "99", nil)
	if err != nil || p != "bytedance/seedance-2.5/text-to-video" || b["duration"] != 30 || b["aspect_ratio"] != "9:16" {
		t.Fatalf("t2v: %q %v %v", p, b, err)
	}
	// i2v: schema NÃO tem aspect_ratio; imagem vai em image_url (string)
	p, b, err = f.Build("anima", "9:16", "2", []string{" ", "https://x/a.png", "https://x/b.png"})
	if err != nil || p != "bytedance/seedance-2.5/image-to-video" {
		t.Fatalf("i2v: %q %v", p, err)
	}
	if _, has := b["aspect_ratio"]; has {
		t.Error("i2v não pode mandar aspect_ratio (schema fechado)")
	}
	if b["image_url"] != "https://x/a.png" || b["duration"] != 4 {
		t.Errorf("i2v corpo: %v", b)
	}
}

func TestBuildDuracaoEnumEAspectoMaisProximo(t *testing.T) {
	h, _ := Lookup("minimax/hailuo-2.3/standard")
	_, b, _ := h.Build("x", "16:9", "5", nil)
	if b["duration"] != 6 {
		t.Errorf("hailuo 5s → %v", b["duration"])
	}
	if _, has := b["aspect_ratio"]; has {
		t.Error("hailuo não tem aspect_ratio")
	}
	_, b, _ = h.Build("x", "", "9", nil)
	if b["duration"] != 10 {
		t.Errorf("hailuo 9s → %v", b["duration"])
	}
	k, _ := Lookup("kling-video/v3.0/pro")
	_, b, _ = k.Build("x", "4:5", "", nil) // 4:5 ~ 1:1
	if b["aspect_ratio"] != "1:1" {
		t.Errorf("kling 4:5 → %v", b["aspect_ratio"])
	}
	if _, has := b["duration"]; has {
		t.Error("sem duração pedida não envia duration (usa o default do modelo)")
	}
}

func TestBuildImagem(t *testing.T) {
	soul, _ := Lookup("higgsfield-ai/soul/v2/standard")
	p, b, err := soul.Build("retrato", "9:16", "", nil)
	if err != nil || p != "higgsfield-ai/soul/v2/standard" || b["aspect_ratio"] != "9:16" {
		t.Fatalf("soul: %q %v %v", p, b, err)
	}
	// referência num modelo que não edita = erro de contrato, nunca ignora em silêncio
	_, _, err = soul.Build("retrato", "1:1", "", []string{"https://x/a.png"})
	if gerr.KindOf(err) != gerr.Config {
		t.Fatalf("soul+ref deveria ser Config, veio %v", err)
	}
	q, _ := Lookup("alibaba/qwen-image-3")
	p, b, err = q.Build("edita", "1:1", "", []string{"https://x/1", "https://x/2", "https://x/3", "https://x/4"})
	if err != nil || p != "alibaba/qwen-image-3/edit" {
		t.Fatalf("qwen edit: %q %v", p, err)
	}
	if urls, _ := b["image_urls"].([]string); len(urls) != 3 {
		t.Errorf("qwen edit aceita no máx. 3 imagens: %v", b["image_urls"])
	}
	p, _, _ = q.Build("t2i", "21:9", "", nil)
	if p != "alibaba/qwen-image-3/text-to-image" {
		t.Errorf("qwen t2i: %q", p)
	}
}

func TestBuildErros(t *testing.T) {
	k, _ := Lookup("kling-video/v3.0/pro")
	if _, _, err := k.Build("  ", "16:9", "5", nil); gerr.KindOf(err) != gerr.Config {
		t.Errorf("t2v sem prompt: %v", err)
	}
	if _, ok := Lookup("nao/existe"); ok {
		t.Error("lookup de modelo fora da tabela deve falhar")
	}
	if len(Models()) < 5 {
		t.Error("tabela curada incompleta")
	}
}

// MAGI-2 (doc lida em 2026-12-12): 1080p fixo, 4–30 s; o i2v aceita aspecto (ao contrário do
// Seedance); referência com até 10 imagens e 5 vídeos.
func TestMagi2(t *testing.T) {
	f, ok := Lookup("sand/magi-2")
	if !ok {
		t.Fatal("lookup")
	}
	p, b, err := f.Build("cena", "9:16", "45", nil)
	if err != nil || p != "sand/magi-2/text-to-video" || b["duration"] != 30 || b["aspect_ratio"] != "9:16" {
		t.Fatalf("t2v: %q %v %v", p, b, err)
	}
	// resolução só vai quando escolhida no id do catálogo (padrão da API já é 1080p)
	if v, _ := Lookup("sand/magi-2@1080p"); true {
		_, vb, _ := v.Build("cena", "9:16", "5", nil)
		if vb["resolution"] != "1080p" {
			t.Errorf("variante @1080p: %v", vb)
		}
	}
	p, b, err = f.Build("anima", "16:9", "2", []string{"https://x/a.png"})
	if err != nil || p != "sand/magi-2/image-to-video" || b["image_url"] != "https://x/a.png" || b["duration"] != 4 || b["aspect_ratio"] != "16:9" {
		t.Fatalf("i2v: %q %v %v", p, b, err)
	}
	p, b, err = f.BuildRef("ref", "9:16", "8", "", []string{"https://x/a.png", "https://x/b.png"}, nil)
	if err != nil || p != "sand/magi-2/reference-to-video" {
		t.Fatalf("ref: %q %v %v", p, b, err)
	}
}
