"""Cortes no ritmo: acha onde a música "bate" e alinha as trocas de cena com essas batidas.

A trilha mais longa que o vídeo é casada pelo FIM (mixagem.plano_trilha corta o começo). Aqui
só se ajusta QUANTO do começo é cortado, dentro de uma janela de até 1 s para trás, para que os
ataques da música (bumbo, caixa, entrada de acorde) caiam nas trocas de cena. O fim continua
casado (no máximo 1 s da cauda da faixa fica de fora) e o resto da mixagem não muda.

Sem numpy: a faixa é decodificada em mono a 8 kHz e a energia é medida por quadro de 32 ms. É
leve o bastante para uma faixa de alguns minutos.
"""

from __future__ import annotations

import math
import subprocess
from array import array

TAXA = 8000
QUADRO = 256                # 32 ms a 8 kHz
JANELA_S = 1.0              # quanto o corte do começo pode recuar
PASSO_S = 0.01
GANHO_MINIMO = 1.15         # o melhor ponto precisa render 15% a mais que o de hoje


def envelope_de_ataques(amostras, quadro=QUADRO):
    """Lista com a força de ataque de cada quadro, de 0 a 1 (subida de energia em escala log)."""
    n = len(amostras) // quadro
    if n < 3:
        return []
    energia = []
    for i in range(n):
        s = 0.0
        base = i * quadro
        for k in range(base, base + quadro):
            v = amostras[k]
            s += v * v
        energia.append(math.log10(s / quadro + 1e-9))
    env = [0.0] + [max(0.0, energia[i] - energia[i - 1]) for i in range(1, n)]
    # Tira a média móvel (~0,5 s) para ficar só o que se destaca do entorno.
    raio = 8
    saida = []
    for i in range(n):
        a, b = max(0, i - raio), min(n, i + raio + 1)
        media = sum(env[a:b]) / (b - a)
        saida.append(max(0.0, env[i] - media))
    pico = max(saida) or 1.0
    return [v / pico for v in saida]


def _forca(env, t, hop_s):
    """Força do ataque mais forte a até 1 quadro de t (tolera o arredondamento do corte)."""
    i = int(round(t / hop_s))
    return max(env[j] for j in range(i - 1, i + 2)) if 0 < i < len(env) - 1 else 0.0


def melhor_inicio(env, hop_s, cortes, inicio_padrao, janela=JANELA_S, passo=PASSO_S, ganho=GANHO_MINIMO):
    """Quanto cortar do começo da faixa para os ataques caírem nas trocas de cena.

    `cortes`: tempos (s, no vídeo) das trocas de cena. Procura em [padrao - janela, padrao]; só
    troca o padrão se o melhor ponto render `ganho` vezes mais. Devolve o início escolhido."""
    if not env or len(cortes) < 2 or inicio_padrao <= 0:
        return inicio_padrao

    def nota(o):
        return sum(_forca(env, o + c, hop_s) for c in cortes)

    atual = nota(inicio_padrao)
    melhor, melhor_nota = inicio_padrao, atual
    passos = int(min(janela, inicio_padrao) / passo)
    for k in range(1, passos + 1):
        o = inicio_padrao - k * passo
        v = nota(o)
        if v > melhor_nota:
            melhor, melhor_nota = o, v
    if melhor_nota < max(atual * ganho, 0.5):
        return inicio_padrao
    return round(melhor, 3)


def ler_amostras(path, taxa=TAXA):
    """Decodifica a faixa em mono float32 a `taxa` Hz."""
    r = subprocess.run(["ffmpeg", "-v", "error", "-i", path, "-ac", "1", "-ar", str(taxa), "-f", "f32le", "-"],
                       capture_output=True, timeout=120)
    if r.returncode != 0:
        raise RuntimeError("decodificação falhou")
    a = array("f")
    a.frombytes(r.stdout[: len(r.stdout) // 4 * 4])
    return a


def inicio_no_ritmo(path, cortes, inicio_padrao):
    """Atalho do servidor: lê a faixa e devolve o início alinhado (ou o padrão)."""
    env = envelope_de_ataques(ler_amostras(path))
    return melhor_inicio(env, QUADRO / TAXA, cortes, inicio_padrao)
