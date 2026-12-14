"""Corte bruto de uma gravação: mantém só os trechos pedidos e junta tudo num vídeo.

O plano (quais trechos ficam) é feito no console, a partir da transcrição com o tempo de cada
palavra (App\\Support\\CorteBruto). Aqui só se valida a lista e se monta o filtro do FFmpeg, com
um fade de 10 ms no áudio de cada emenda para não estalar.
"""

from __future__ import annotations

MAX_TRECHOS = 400
FADE = 0.01


def validar_trechos(trechos, duracao: float) -> list[tuple[float, float]]:
    """Trechos [[inicio, fim], ...] em ordem, dentro do vídeo, sem sobrepor. Erro = ValueError."""
    if not isinstance(trechos, list) or not trechos:
        raise ValueError("trechos vazios")
    if len(trechos) > MAX_TRECHOS:
        raise ValueError("trechos demais (máximo %d)" % MAX_TRECHOS)
    dur = float(duracao or 0)
    out: list[tuple[float, float]] = []
    anterior = 0.0
    for t in trechos:
        if not isinstance(t, (list, tuple)) or len(t) != 2:
            raise ValueError("trecho inválido")
        a, b = float(t[0]), float(t[1])
        if dur > 0:
            b = min(b, dur)
        if a < 0 or b - a < 0.05:
            raise ValueError("trecho inválido")
        if a < anterior - 1e-6:
            raise ValueError("trechos fora de ordem ou sobrepostos")
        out.append((round(a, 3), round(b, 3)))
        anterior = b
    return out


def filtro(trechos: list[tuple[float, float]], com_audio: bool = True) -> str:
    """filter_complex que corta cada trecho e concatena. Saídas: [v] e, com áudio, [a]."""
    partes = []
    juntar = []
    for i, (a, b) in enumerate(trechos):
        partes.append("[0:v]trim=start=%.3f:end=%.3f,setpts=PTS-STARTPTS[v%d]" % (a, b, i))
        if com_audio:
            fim = max(0.0, (b - a) - FADE)
            partes.append(
                "[0:a]atrim=start=%.3f:end=%.3f,asetpts=PTS-STARTPTS,"
                "afade=t=in:d=%.2f,afade=t=out:st=%.3f:d=%.2f[a%d]" % (a, b, FADE, fim, FADE, i)
            )
            juntar.append("[v%d][a%d]" % (i, i))
        else:
            juntar.append("[v%d]" % i)
    n = len(trechos)
    partes.append("%sconcat=n=%d:v=1:a=%d%s" % ("".join(juntar), n, 1 if com_audio else 0, "[v][a]" if com_audio else "[v]"))
    return ";".join(partes)
