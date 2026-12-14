package content

import (
	_ "embed"
	"encoding/json"
	"fmt"
	"strings"
)

// Cidades que o globo 3D do motion-renderer sabe desenhar. Cópia de
// media/motion-renderer/cidades.json (o teste TestCidadesDoGlobo_IgualAoRenderer confere): com ela o
// roteiro recusa cidade desconhecida aqui, antes de virar um render reprovado no meio da peça.
//
//go:embed cidades_globo.json
var cidadesGloboJSON []byte

var cidadesGlobo = func() struct {
	Cidades  map[string][2]float64 `json:"cidades"`
	Apelidos map[string]string     `json:"apelidos"`
} {
	var l struct {
		Cidades  map[string][2]float64 `json:"cidades"`
		Apelidos map[string]string     `json:"apelidos"`
	}
	if err := json.Unmarshal(cidadesGloboJSON, &l); err != nil {
		panic("cidades_globo.json inválido: " + err.Error())
	}
	return l
}()

// cidadeDoGlobo diz se o nome (com ou sem acento, ou apelido como "SP" e "New York") está na lista.
func cidadeDoGlobo(nome string) bool {
	k := normalizeForMatch(nome)
	if a, ok := cidadesGlobo.Apelidos[k]; ok {
		k = a
	}
	_, ok := cidadesGlobo.Cidades[k]
	return ok
}

// conferirCidadesDoGlobo recusa, pelo nome, a primeira cidade que o globo não conhece.
func conferirCidadesDoGlobo(itens []string) error {
	for _, it := range itens {
		for _, c := range strings.Split(it, ">") {
			if c = strings.TrimSpace(c); c != "" && !cidadeDoGlobo(c) {
				return fmt.Errorf("cidade fora da lista do globo: %q", c)
			}
		}
	}
	return nil
}
