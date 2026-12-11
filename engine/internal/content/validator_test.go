package content

import "testing"

func TestValidateVoxCenas_Valido(t *testing.T) {
	cenas := []VoxCenaPronta{
		{ClipURL: "https://media.example.com/a.mp4", Script: "O custo caiu pela metade."},
		{ClipURL: "https://media.example.com/b.mp4", ImageBURL: "https://media.example.com/b.jpg", Script: "Veja o resultado final."},
	}
	issues := ValidateVoxCenas(cenas, true)
	if len(BlockersOf(issues)) != 0 {
		t.Fatalf("esperava 0 blockers, recebeu: %+v", issues)
	}
}

func TestValidateVoxCenas_DetectaErrosPorCena(t *testing.T) {
	cenas := []VoxCenaPronta{
		{ClipURL: "ftp://invalido/a.mp4", Script: "ok"},
		{ClipURL: "https://media.example.com/b.mp4", Script: "", Caption: ""},
	}
	issues := ValidateVoxCenas(cenas, true)
	blockers := BlockersOf(issues)
	if len(blockers) != 2 {
		t.Fatalf("esperava 2 blockers, recebeu %d: %+v", len(blockers), blockers)
	}
	if blockers[0].SceneIndex != 1 || blockers[0].Code != "clip_url_invalid" {
		t.Fatalf("blocker[0] inesperado: %+v", blockers[0])
	}
	if blockers[1].SceneIndex != 2 || blockers[1].Code != "script_missing" {
		t.Fatalf("blocker[1] inesperado: %+v", blockers[1])
	}
}

func TestReviewScript_NuncaDigaSemFalsoPositivo(t *testing.T) {
	scripts := []string{
		"Olá pessoal, hoje vamos falar de inovação sem promessa milagrosa.",
		"Nosso método entrega resultado consistente.",
		"A mudança funciona muito bem, mas depende do contexto.",
	}
	res := ReviewScript(scripts, []string{"promessa milagrosa", "barato"}, 200)
	if res.OK {
		t.Fatalf("esperava OK=false por termo proibido")
	}
	if len(res.Blockers) != 1 || res.Blockers[0].Code != "forbidden_term" || res.Blockers[0].SceneIndex != 1 {
		t.Fatalf("blockers inesperados: %+v", res.Blockers)
	}
	// Deve avisar abertura fraca (cena 1) e fecho com ressalva (cena 3)
	codes := map[string]bool{}
	for _, w := range res.Warnings {
		codes[w.Code] = true
	}
	if !codes["weak_opening"] || !codes["weak_closing"] {
		t.Fatalf("esperava warnings weak_opening e weak_closing, recebeu: %+v", res.Warnings)
	}
}

func TestReviewScript_NaoDisparaEmSubstringDePalavra(t *testing.T) {
	scripts := []string{
		"A plataforma acelerou o processo em 3x.",
		"Resultado entregue no prazo.",
	}
	// "caro" não deve casar com "acelerou" ou "carrossel"
	res := ReviewScript(scripts, []string{"caro", "lixo"}, 260)
	if !res.OK || len(res.Blockers) != 0 {
		t.Fatalf("esperava OK=true sem falso positivo, recebeu: %+v", res)
	}
}
