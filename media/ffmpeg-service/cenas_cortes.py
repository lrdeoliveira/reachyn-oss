"""Detecção determinística de cortes reais de cena via FFmpeg (inspirado no rea-video).

Analisa o output do filtro `select='gt(scene,THRESHOLD)',showinfo` para medir:
- timestamps de corte
- duração média por plano (avg_shot_sec)
- cortes por minuto (cuts_per_min)
- cadência (rapido / medio / lento)
- frações ótimas (0..1) no meio de cada plano para extração de keyframes limpos
"""

from __future__ import annotations

import re

_PTS_RE = re.compile(r"pts_time:([0-9]+(?:\.[0-9]+)?)")


def parse_showinfo_cuts(stderr_text: str, duration: float, min_gap: float = 0.45) -> list[float]:
    """Extrai timestamps de corte (segundos) do stderr do filtro showinfo."""
    dur = max(0.0, float(duration or 0.0))
    cuts: list[float] = []
    for m in _PTS_RE.finditer(stderr_text or ""):
        try:
            t = float(m.group(1))
        except ValueError:
            continue
        if t <= 0.15 or (dur > 0 and t >= dur - 0.15):
            continue
        if cuts and (t - cuts[-1]) < min_gap:
            continue
        cuts.append(round(t, 3))
    return cuts


def summarize_shots(cuts: list[float], duration: float, max_fractions: int = 8) -> dict:
    """Calcula métricas de ritmo de corte e frações no meio de cada plano."""
    dur = max(0.5, float(duration or 0.0))
    bounds = [0.0] + [c for c in cuts if 0.0 < c < dur] + [dur]
    shot_durs = [round(bounds[i + 1] - bounds[i], 3) for i in range(len(bounds) - 1) if bounds[i + 1] > bounds[i]]
    shot_count = max(1, len(shot_durs))
    avg_shot = round(sum(shot_durs) / shot_count, 2) if shot_durs else round(dur, 2)
    cuts_per_min = round((len(cuts) / dur) * 60.0, 1)

    if avg_shot <= 2.2:
        cadence = "rapido"
    elif avg_shot <= 4.5:
        cadence = "medio"
    else:
        cadence = "lento"

    # Pega o ponto médio de cada plano (evita extrair frame no meio de uma transição)
    mid_fracs = [
        round(((bounds[i] + bounds[i + 1]) / 2.0) / dur, 4)
        for i in range(len(bounds) - 1)
    ]
    limit = max(1, min(16, int(max_fractions or 8)))
    if len(mid_fracs) > limit:
        step = (len(mid_fracs) - 1) / float(limit - 1) if limit > 1 else 1.0
        mid_fracs = [mid_fracs[int(round(i * step))] for i in range(limit)]
    elif len(mid_fracs) < 3:
        # Plano único longo: amostra uniforme segura
        mid_fracs = [0.12, 0.38, 0.62, 0.88]

    return {
        "duration": round(dur, 2),
        "cuts": cuts,
        "shot_count": shot_count,
        "avg_shot_sec": avg_shot,
        "cuts_per_min": cuts_per_min,
        "cadence": cadence,
        "fractions": mid_fracs,
    }
