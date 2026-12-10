"""Mixagem por camadas, trilha casada com o fim e capa nos primeiros quadros.

Funções PURAS (montam texto de filtro do ffmpeg a partir de números) separadas das poucas que
rodam ffmpeg (medir_lufs, medir_mix, aplicar_capa). As puras têm teste unitário; as que rodam
ffmpeg têm teste de integração com sinais sintéticos (test_mixagem.py).

REGRA FIXA DA MIXAGEM (live do Antares, 2026-12-10, seção "Áudio"):
  voz no topo · música abaixo, com atenuação automática sob a voz · ambiência mais baixa ·
  efeitos pontuais. Cada camada é MEDIDA (loudness integrado, EBU R128) e levada ao seu alvo
  com ganho estático; só então entra no mix. Assim a ordem vale qualquer que seja o volume
  em que a faixa chegou (TTS a −28, música gerada a −9: medido em produção, varia por provedor).

NORMALIZAÇÃO FINAL em duas passagens (loudnorm medindo e depois aplicando em modo linear):
  integrado −14 LUFS, pico verdadeiro alvo −1,5 dBTP (teto exigido ≤ −1), LRA 11.
  −14 LUFS é a referência de fato de YouTube/Instagram/TikTok (o YouTube abaixa o que passa de
  −14 e não sobe o que fica abaixo; Instagram e TikTok não publicam número, a prática de
  mercado é a mesma). O pico vai a −1,5 e não a −1 porque a codificação AAC cria picos entre
  amostras de alguns décimos de dB: medido depois do AAC, o arquivo final fica ≤ −1 dBTP.
  Duas passagens porque a passagem única do loudnorm trabalha em modo dinâmico (comprime a
  peça para acertar o alvo em tempo real); com as medidas da 1ª passagem ele aplica um ganho
  linear e preserva a dinâmica que a mixagem acabou de montar.
"""
import json
import math
import os
import re
import subprocess

# ───────── Níveis (config) ─────────
# Alvo de loudness integrado (LUFS) de CADA camada antes do mix, e os parâmetros do ducking.
# Sobrescrevíveis por env (MIX_VOZ=-15, MIX_MUSICA=-27 …) sem mexer no código.
NIVEIS_PADRAO = {
    "voz": -16.0,          # narração / fala: a referência, sempre no topo
    "musica": -26.0,       # trilha sob narração: 10 LU abaixo da voz ANTES do ducking
    "musica_solo": -16.0,  # trilha sem voz nenhuma: ela é a protagonista
    "ambiencia": -32.0,    # som-ambiente: abaixo da música
    "base": -30.0,         # áudio original dos clipes quando há narração (foley)
    "efeito": -24.0,       # efeito pontual (SFX curto)
    "ganho_max": 24.0,     # teto (dB) do ganho de correção por camada, para cima ou para baixo
    # Ducking (sidechaincompress com a voz como chave): ~6 dB a mais de atenuação sob a fala.
    "duck_threshold": 0.05,
    "duck_ratio": 4.0,
    "duck_attack": 20.0,
    "duck_release": 400.0,
}

ALVO_FINAL = {"I": -14.0, "TP": -1.5, "LRA": 11.0}
TETO_PICO = -1.0  # o que o arquivo final tem de respeitar (medido depois do AAC)

PAPEIS = ("voz", "musica", "ambiencia", "base", "efeito")
_DUCKADOS = ("musica", "ambiencia", "base")


def carregar_niveis(env=None):
    """NIVEIS_PADRAO com overrides MIX_<CHAVE> do ambiente (valor inválido é ignorado)."""
    env = os.environ if env is None else env
    niveis = dict(NIVEIS_PADRAO)
    for k in niveis:
        v = env.get("MIX_" + k.upper())
        if v is None or str(v).strip() == "":
            continue
        try:
            niveis[k] = float(v)
        except ValueError:
            pass
    return niveis


def ganho_db(medido, alvo, limite=24.0):
    """Ganho (dB) que leva uma camada medida em `medido` LUFS até `alvo`.

    Medida ausente ou em silêncio (≤ −60 LUFS: clipe mudo, efeito curtíssimo que não passa o
    gate do R128) → 0 dB: não há o que corrigir e subir 40 dB de ruído seria desastre."""
    if medido is None or medido <= -60.0:
        return 0.0
    return max(-limite, min(limite, alvo - medido))


def _n(x):
    return ("%.3f" % x).rstrip("0").rstrip(".")


def grafo_mixagem(camadas, duracao, niveis=None, normalizacao=None, saida="[a]"):
    """Monta o filter_complex da mixagem por camadas.

    camadas: lista de dicts
      - papel: voz | musica | ambiencia | base | efeito
      - rotulo: entrada no grafo ("[1:a]", "[mcasada]")
      - medido: LUFS integrado medido da camada (None = sem medida → ganho 0)
      - pre: cadeia opcional aplicada antes do ganho ("highpass=f=80")
      - atraso: segundos (efeito pontual entra no seu instante)
      - extra_db: ajuste fino por camada somado ao alvo (ex.: ganho do SFX da cena)
    duracao: segundos do vídeo — toda camada é completada/cortada nessa medida.
    normalizacao: filtro final aplicado no mix (loudnorm de 1ª ou 2ª passagem); None = nenhum.

    Retorna a lista de instruções (juntar com ';'); o rótulo final é `saida`.
    """
    niveis = niveis or NIVEIS_PADRAO
    # Voz medida em silêncio (clipe mudo) não conta: a trilha volta a ser a protagonista.
    tem_voz = any(c["papel"] == "voz" and (c.get("medido") is None or c["medido"] > -60.0) for c in camadas)
    fc = []
    vozes, outras = [], []
    for i, c in enumerate(camadas):
        papel = c["papel"]
        if papel not in PAPEIS:
            raise ValueError("papel desconhecido: %s" % papel)
        alvo_key = "musica_solo" if (papel == "musica" and not tem_voz) else papel
        g = ganho_db(c.get("medido"), niveis[alvo_key], niveis["ganho_max"]) + float(c.get("extra_db") or 0.0)
        cadeia = []
        atraso = float(c.get("atraso") or 0.0)
        if atraso > 0:
            cadeia.append("adelay=%d:all=1" % int(round(atraso * 1000)))
        if c.get("pre"):
            cadeia.append(c["pre"])
        cadeia.append("aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo")
        cadeia.append("volume=%sdB" % _n(g))
        cadeia.append("apad,atrim=end=%s,asetpts=PTS-STARTPTS" % _n(duracao))
        lab = "[c%d]" % i
        fc.append("%s%s%s" % (c["rotulo"], ",".join(cadeia), lab))
        (vozes if papel == "voz" else outras).append((papel, lab))

    duck = [o for o in outras if o[0] in _DUCKADOS]
    entradas = []
    if vozes:
        if len(vozes) > 1:
            fc.append("%samix=inputs=%d:duration=longest:normalize=0[vz]" % ("".join(l for _, l in vozes), len(vozes)))
            voz = "[vz]"
        else:
            voz = vozes[0][1]
        if duck:
            chaves = ["[k%d]" % k for k in range(len(duck))]
            fc.append("%sasplit=%d[vmix]%s" % (voz, len(duck) + 1, "".join(chaves)))
            entradas.append("[vmix]")
        else:
            entradas.append(voz)
        comp = "sidechaincompress=threshold=%s:ratio=%s:attack=%s:release=%s" % (
            _n(niveis["duck_threshold"]), _n(niveis["duck_ratio"]), _n(niveis["duck_attack"]), _n(niveis["duck_release"]))
        k = 0
        for papel, lab in outras:
            if papel in _DUCKADOS:
                fc.append("%s[k%d]%s[d%s]" % (lab, k, comp, lab[1:-1]))
                entradas.append("[d%s]" % lab[1:-1])
                k += 1
            else:
                entradas.append(lab)
    else:
        entradas += [lab for _, lab in outras]

    fim = ("," + normalizacao) if normalizacao else ""
    fc.append("%samix=inputs=%d:duration=first:dropout_transition=0:normalize=0%s,aresample=44100%s"
              % ("".join(entradas), len(entradas), fim, saida))
    return fc


def loudnorm_medir(alvo=None):
    a = alvo or ALVO_FINAL
    return "loudnorm=I=%s:TP=%s:LRA=%s:print_format=json" % (_n(a["I"]), _n(a["TP"]), _n(a["LRA"]))


def _medidas_validas(medidas):
    try:
        v = tuple(float(medidas[k]) for k in ("input_i", "input_tp", "input_lra", "input_thresh"))
    except (KeyError, TypeError, ValueError):
        return None
    if not all(math.isfinite(x) for x in v) or v[0] <= -70:
        return None
    return v


def loudnorm_aplicar(medidas, alvo=None):
    """2ª passagem: ganho linear a partir das medidas da 1ª. Medidas ausentes/inválidas →
    passagem única (dinâmica), que ainda acerta o alvo — só não preserva tanto a dinâmica.

    Sem `offset`: o target_offset da 1ª passagem descreve o que o modo DINÂMICO dela errou
    (medido: +10 dB num sinal com estalos) e somá-lo ao ganho linear estoura o alvo."""
    a = alvo or ALVO_FINAL
    base = "loudnorm=I=%s:TP=%s:LRA=%s" % (_n(a["I"]), _n(a["TP"]), _n(a["LRA"]))
    v = _medidas_validas(medidas or {})
    if v is None:
        return base
    mi, mtp, mlra, mth = v
    return base + ":measured_I=%s:measured_TP=%s:measured_LRA=%s:measured_thresh=%s:linear=true" % (
        _n(mi), _n(mtp), _n(mlra), _n(mth))


def ganho_com_limitador(medidas, alvo=None):
    """Ganho (dB) inicial para o caminho ganho+limitador, ou None se o ganho linear até o alvo
    cabe sob o teto de pico (caso normal: loudnorm linear direto).

    Pico alto e loudness baixo (estalo, consoante explosiva, batida seca): sem limitador o
    loudnorm cai no modo dinâmico e para ANTES do alvo (medido: −16,8 LUFS no teste de estalos sobre ruído, alvo −14)."""
    a = alvo or ALVO_FINAL
    v = _medidas_validas(medidas or {})
    if v is None:
        return None
    ganho = a["I"] - v[0]
    return ganho if v[1] + ganho > a["TP"] else None


def cadeia_limitador(ganho, alvo=None):
    """Ganho primeiro, depois o limitador com lookahead aparando os picos 1 dB abaixo do teto
    (folga porque ele mede pico de amostra, não verdadeiro). `latency=true` compensa o
    lookahead: nada se desloca no tempo (voz e legenda continuam onde estavam)."""
    a = alvo or ALVO_FINAL
    teto = max(0.0625, min(1.0, 10 ** ((a["TP"] - 1.0) / 20.0)))
    return "volume=%sdB,alimiter=limit=%s:attack=5:release=50:level=false:latency=true" % (_n(ganho), _n(teto))


def ler_json_loudnorm(stderr):
    """Extrai o último bloco JSON que o loudnorm imprime no stderr (print_format=json)."""
    blocos = re.findall(r"\{[^{}]*\"input_i\"[^{}]*\}", stderr or "", re.S)
    if not blocos:
        return None
    try:
        return json.loads(blocos[-1])
    except ValueError:
        return None


# ───────── Trilha casada com o fim ─────────
TRILHA_PADRAO = {
    "fade_in": 0.8,       # entrada curta quando o início da faixa é cortado
    "subida_db": 2.0,     # leve subida no final (a música "fecha" o vídeo)
    "subida_seg": 3.0,
    "emenda": 1.5,        # crossfade entre repetições quando a faixa é curta
    "fade_out": 2.0,      # saída quando a faixa repetida é cortada no fim do vídeo
}


def plano_trilha(dur_musica, dur_video, cfg=None):
    """Decide como casar a faixa com o vídeo (números puros, testáveis).

    Retorna dict: modo ("cortar_inicio" | "repetir"), inicio (s cortados do começo),
    copias, emenda (s de crossfade)."""
    cfg = cfg or TRILHA_PADRAO
    if dur_musica <= 0 or dur_video <= 0:
        raise ValueError("durações precisam ser positivas")
    if dur_musica >= dur_video:
        return {"modo": "cortar_inicio", "inicio": dur_musica - dur_video, "copias": 1, "emenda": 0.0}
    xf = min(cfg["emenda"], dur_musica / 3.0)
    copias = int(math.ceil((dur_video - xf) / (dur_musica - xf)))
    copias = max(2, min(copias, 60))
    return {"modo": "repetir", "inicio": 0.0, "copias": copias, "emenda": xf}


def grafo_trilha_casada(entrada, saida, dur_musica, dur_video, cfg=None, prefixo="tc"):
    """Instruções de filter_complex que casam a faixa `entrada` com um vídeo de `dur_video` s.

    Faixa mais longa: corta o INÍCIO (o fim da música coincide com o fim do vídeo), fade-in
    curto e leve subida nos últimos segundos. Faixa mais curta: repete com emenda suave
    (acrossfade) e fecha com fade-out exatamente no último instante do vídeo."""
    cfg = cfg or TRILHA_PADRAO
    p = plano_trilha(dur_musica, dur_video, cfg)
    D = dur_video
    if p["modo"] == "cortar_inicio":
        a = max(0.0, D - cfg["subida_seg"])
        subida = ("volume='if(gte(t,%s),pow(10,%s*min(1,(t-%s)/%s)/20),1)':eval=frame"
                  % (_n(a), _n(cfg["subida_db"]), _n(a), _n(max(0.1, cfg["subida_seg"]))))
        fi = min(cfg["fade_in"], D / 4.0)
        return ["%satrim=start=%s,asetpts=PTS-STARTPTS,afade=t=in:st=0:d=%s,%s,atrim=end=%s%s"
                % (entrada, _n(p["inicio"]), _n(fi), subida, _n(D), saida)]
    n, xf = p["copias"], p["emenda"]
    labs = ["[%s%d]" % (prefixo, k) for k in range(n)]
    fc = ["%sasplit=%d%s" % (entrada, n, "".join(labs))]
    atual = labs[0]
    for k in range(1, n):
        prox = "[%sx%d]" % (prefixo, k)
        fc.append("%s%sacrossfade=d=%s:c1=qsin:c2=qsin%s" % (atual, labs[k], _n(xf), prox))
        atual = prox
    fo = min(cfg["fade_out"], D / 3.0)
    fc.append("%satrim=end=%s,asetpts=PTS-STARTPTS,afade=t=out:st=%s:d=%s%s"
              % (atual, _n(D), _n(max(0.0, D - fo)), _n(fo), saida))
    return fc


# ───────── Capa nos primeiros quadros ─────────
CAPA_QUADROS = 5


def capa_padrao_ligada(aspect):
    """A capa nos primeiros quadros nasce LIGADA no vertical (Reels/Shorts/WhatsApp usam o
    1º quadro como miniatura) e desligada no horizontal (o YouTube usa a capa enviada à parte)."""
    return str(aspect or "9:16") != "16:9"


def grafo_capa(largura, altura, quadros=CAPA_QUADROS):
    """Sobrepõe a imagem [1:v] (escala+recorte para cobrir o quadro) nos `quadros` primeiros
    quadros de [0:v]. Só o vídeo é refeito: áudio e legenda (já queimada) não se movem."""
    q = max(1, min(int(quadros), 30))
    return ("[1:v]scale=%d:%d:force_original_aspect_ratio=increase,crop=%d:%d,setsar=1,format=yuv420p[capa];"
            "[0:v][capa]overlay=0:0:eof_action=repeat:enable='lt(n,%d)',format=yuv420p[v]"
            % (largura, altura, largura, altura, q))


# ───────── Partes que rodam ffmpeg ─────────

def medir_lufs(path):
    """Loudness integrado (LUFS) do áudio de `path`, ou None se não der para medir."""
    r = subprocess.run(["ffmpeg", "-hide_banner", "-nostats", "-i", path, "-vn", "-af",
                        "loudnorm=print_format=json", "-f", "null", "-"],
                       capture_output=True, text=True)
    j = ler_json_loudnorm(r.stderr)
    try:
        v = float(j["input_i"]) if j else None
    except (TypeError, ValueError):
        return None
    return v if v is not None and math.isfinite(v) else None


def medir_mix(inputs, fc_sem_saida):
    """1ª passagem: roda o grafo só no áudio, com loudnorm medindo, e devolve as medidas.

    `fc_sem_saida` é a lista de instruções cujo último elemento termina em [a]."""
    r = subprocess.run(["ffmpeg", "-hide_banner", "-nostats", "-y"] + inputs +
                       ["-filter_complex", ";".join(fc_sem_saida), "-map", "[a]", "-f", "null", "-"],
                       capture_output=True, text=True)
    return ler_json_loudnorm(r.stderr) if r.returncode == 0 else None


def mixar_duas_passagens(inputs, camadas, duracao, niveis=None, alvo=None, extras=None):
    """Monta e mede a mixagem; devolve o filter_complex FINAL e as medidas da 1ª passagem.

    extras: instruções que vêm antes das camadas (ex.: trilha casada → [mcasada]).
    Passagem 1 mede o mix; a final aplica o ganho linear medido. Se o ganho até o alvo estourar
    o pico, entra ganho+limitador com até 3 medições a mais (só áudio, segundos cada)."""
    extras = list(extras or [])
    passo1 = extras + grafo_mixagem(camadas, duracao, niveis, loudnorm_medir(alvo))
    medidas = medir_mix(inputs, passo1)
    ganho = ganho_com_limitador(medidas, alvo)
    if ganho is None:
        final = loudnorm_aplicar(medidas or {}, alvo)
    else:
        # O limitador come loudness (quanto, depende do sinal): mede o resultado e corrige o
        # ganho até chegar a 0,5 LU do alvo — no máximo 3 medições só de áudio, ganho extra
        # limitado a +9 dB para não esmagar a peça.
        a = alvo or ALVO_FINAL
        g0, med_lim = ganho, None
        for _ in range(3):
            med_lim = medir_mix(inputs, extras + grafo_mixagem(
                camadas, duracao, niveis, cadeia_limitador(ganho, alvo) + "," + loudnorm_medir(alvo)))
            v = _medidas_validas(med_lim or {})
            if v is None or abs(a["I"] - v[0]) <= 0.5:
                break
            ganho = min(g0 + 9.0, ganho + (a["I"] - v[0]))
        final = cadeia_limitador(ganho, alvo) + "," + loudnorm_aplicar(med_lim or {}, alvo)
    return extras + grafo_mixagem(camadas, duracao, niveis, final), medidas


def aplicar_capa(video, capa, saida, largura, altura, quadros=CAPA_QUADROS):
    """Grava `saida` com a capa nos primeiros quadros. Áudio copiado bit a bit."""
    r = subprocess.run(["ffmpeg", "-hide_banner", "-y", "-i", video, "-i", capa,
                        "-filter_complex", grafo_capa(largura, altura, quadros),
                        "-map", "[v]", "-map", "0:a?", "-c:v", "libx264", "-pix_fmt", "yuv420p",
                        "-fps_mode", "passthrough", "-c:a", "copy", "-movflags", "+faststart", saida],
                       capture_output=True, text=True)
    return r.returncode == 0 and os.path.exists(saida) and os.path.getsize(saida) > 0
