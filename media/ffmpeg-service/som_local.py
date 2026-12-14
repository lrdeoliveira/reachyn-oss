"""Efeito sonoro e ambiência GRÁTIS, gerados aqui mesmo, sem rede.

Usa o earshot (github.com/Leonxlnx/earshot, MIT, preso no commit da v1.0.0 pelo Dockerfile). O
som sai do código dele, aprendido de gravações em domínio público ou CC0 (BigSoundBank, Kenney,
VCSL, Freesound CC0); o que ele renderiza é de quem renderizou, uso comercial livre, sem crédito.

O earshot escolhe um som do catálogo (922) pelo pedido em palavras. Quando nada do catálogo bate,
ele chuta e avisa ("the pick is a guess: no job or sound word matched"). Chute não serve: um som
errado na cena é pior que nenhum. O outro aviso de dúvida ("another kind of sound fits almost as
well") é escolha boa entre sons parecidos e vale. No chute estas funções devolvem None e quem
chamou cai no gerador pago (se tiver chave) ou segue sem o som, como já fazia em qualquer falha.

SOM_LOCAL=off desliga (volta tudo para o gerador pago).
"""

import json
import os
import subprocess

BIN = os.environ.get("EARSHOT_BIN", "earshot")
# Ambiência boa é cama em laço ou ruído de lugar; "music" é trilha, e trilha não é ambiência.
TIPOS_DE_AMBIENCIA = ("bed", "noise")


def ativo():
    return os.environ.get("SOM_LOCAL", "on").strip().lower() != "off"


def _fazer(pedido, dur, saida, timeout=90):
    """Roda `earshot make` e devolve o JSON da resposta, ou None em qualquer falha."""
    pedido = " ".join(str(pedido or "").split())[:300]
    if not ativo() or not pedido:
        return None
    try:
        # O pedido vai depois do "--": nunca é lido como opção, mesmo começando com hífen.
        r = subprocess.run([BIN, "make", "-o", saida, "--dur", "%.2f" % float(dur), "--json", "--", pedido],
                           capture_output=True, text=True, timeout=timeout,
                           env={**os.environ, "NUMBA_CACHE_DIR": os.environ.get("NUMBA_CACHE_DIR", "/tmp/numba")})
        if r.returncode != 0:
            return None
        d = json.loads(r.stdout)
    except Exception:
        return None
    if not isinstance(d, dict) or not os.path.exists(saida) or os.path.getsize(saida) == 0:
        return None
    return d


def _chute(d):
    return "no job or sound word matched" in str(d.get("summary", ""))


def _tipo(d):
    takes = d.get("takes") or []
    return str(takes[0].get("kind", "")) if takes and isinstance(takes[0], dict) else ""


def _descartar(saida):
    try:
        os.remove(saida)
    except OSError:
        pass


def efeito(pedido, dur, saida):
    """Um efeito curto (papel, whoosh, clique, porta). Caminho do WAV ou None."""
    d = _fazer(pedido, max(0.5, min(11.0, float(dur or 3.0))), saida)
    if d is None:
        return None
    if _chute(d):
        _descartar(saida)
        return None
    return saida


def ambiencia(pedido, dur, saida):
    """Cama de ambiente (chuva, rua, floresta, sala). Sai em laço sem emenda e a mixagem repete
    até o fim do vídeo, então 20 s bastam (renderizar mais só demora: ~1 s de CPU por segundo).
    Caminho do WAV ou None."""
    d = _fazer(pedido, max(10.0, min(20.0, float(dur or 20.0))), saida)
    if d is None:
        return None
    if _chute(d) or _tipo(d) not in TIPOS_DE_AMBIENCIA:
        _descartar(saida)
        return None
    return saida
