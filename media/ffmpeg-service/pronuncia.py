"""Voz do canal (2026-12-10): o texto que a VOZ fala pode diferir do que a LEGENDA mostra.

O console manda em cada beat o `script` (grafia original: legenda e post), o `say` (o que a voz
fala: dicionário de pronúncia do perfil + números por extenso) e o `say_map`, pares
[exibido, falado] que cobrem o texto inteiro, sempre cortados em espaço.

A legenda word-level nasce do alinhamento da voz — ou seja, das palavras FALADAS. `legenda_original`
troca essas palavras pela grafia original sem perder o relógio: cada par ocupa as N palavras
faladas dele; trecho sem troca mantém o tempo palavra a palavra; trecho trocado ("R$ 50" falado
como "cinquenta reais") espalha as palavras exibidas por igual no intervalo real em que a voz
falou o trecho. Se a contagem não bate (a voz juntou ou partiu palavras), espalha o texto exibido
no tempo total da fala: a legenda nunca mostra a grafia "de falar".

Mesma regra de App\\Support\\TextoFalado::realinhar no console. Funções puras, sem rede.
"""

SPEED_MIN, SPEED_MAX = 0.7, 1.2  # limite do motor de voz (voice_settings.speed)


def texto_para_voz(beat):
    """O que a voz fala neste beat: `say` quando o console mandou, senão o `script`."""
    say = (beat.get("say") or "").strip()
    return say or (beat.get("script") or "")


def com_velocidade(settings, speed):
    """voice_settings + `speed` (preso a 0.7..1.2). Sem velocidade (0/None/1.0) devolve o dict
    intacto — o body de sempre, byte a byte."""
    try:
        v = float(speed or 0)
    except (TypeError, ValueError):
        v = 0.0
    if v <= 0 or abs(v - 1.0) < 1e-9:
        return settings
    out = dict(settings or {})
    out["speed"] = round(min(max(v, SPEED_MIN), SPEED_MAX), 2)
    return out


def _palavras(s):
    return (s or "").split()


def legenda_original(words, say_map):
    """words: [(texto_falado, ini, fim)] do alinhamento; say_map: [[exibido, falado], ...].
    Devolve [(texto_exibido, ini, fim)]. Sem say_map devolve `words` intacto."""
    if not words or not say_map:
        return words
    pares = [(str(p[0]), str(p[1])) for p in say_map if isinstance(p, (list, tuple)) and len(p) == 2]
    if not pares:
        return words

    def espalhar(exibidas, ini, fim):
        n = len(exibidas)
        passo = max(0.0, fim - ini) / n if n else 0.0
        return [(w, round(ini + k * passo, 3), round(ini + (k + 1) * passo, 3)) for k, w in enumerate(exibidas)]

    ini_total = words[0][1] or 0.0
    fim_total = words[-1][2] or ini_total
    total = sum(len(_palavras(f)) for _, f in pares)
    if total != len(words):
        return espalhar([w for e, _ in pares for w in _palavras(e)], ini_total, fim_total)

    out, pos = [], 0
    for exibido, falado in pares:
        n = len(_palavras(falado))
        exibidas = _palavras(exibido)
        if n == 0:
            t = words[pos - 1][2] if pos > 0 else ini_total
            out.extend(espalhar(exibidas, t, t))
            continue
        trecho = words[pos:pos + n]
        pos += n
        if exibido == falado:
            out.extend((exibidas[k] if k < len(exibidas) else w[0], w[1], w[2]) for k, w in enumerate(trecho))
            continue
        out.extend(espalhar(exibidas, trecho[0][1] or 0.0, trecho[-1][2] or trecho[0][1] or 0.0))
    return out
