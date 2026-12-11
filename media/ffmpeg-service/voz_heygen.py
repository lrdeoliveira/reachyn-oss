"""🎙️ Voz da HeyGen (Voice 1) para TODO ponto que gera narração no serviço de mídia (2026-12-11).

A narração é escolhida em qualquer tela; quando o modelo é `heygen-voice-1` ou
`heygen-voice-1-turbo`, a fala sai daqui em vez do provedor de voz padrão. `sintetizar` devolve o
MESMO formato da rota com tempos do provedor padrão ({audio_base64, alignment:{characters,
character_start_times_seconds, character_end_times_seconds}}), então legenda por palavra, duração
da cena e mixagem seguem iguais.

Contrato (doc oficial developers.heygen.com/docs/voices/heygen-voice-speech, lida em 2026-12-11):
POST https://api.heygen.com/v3/models/audio/tts, header X-Api-Key, síncrono. `with_timestamps`
traz `original_characters` [{text,start_time,end_time}], um por caractere do texto enviado.
`output_format` pede MP3. Vozes "instant" ignoram `speed` (não dá erro).
"""
import base64
import json
import os
import urllib.request

MODELOS = ("heygen-voice-1", "heygen-voice-1-turbo")
URL = "https://api.heygen.com/v3/models/audio/tts"
SPEED_MIN, SPEED_MAX = 0.5, 2.0


def e_heygen(model):
    """O modelo de narração pedido é a voz da HeyGen?"""
    return (model or "").strip().lower() in MODELOS


def _lang_curto(lang):
    """A API quer "pt"/"en"; o Reachyn usa "pt-BR"/"en-US"."""
    l = (lang or "").strip().lower().replace("_", "-")
    return l.split("-")[0] if l else ""


def montar_pedido(text, voice_id, model, lang=None, speed=None, with_ts=True):
    """Corpo do pedido (separado para teste)."""
    body = {
        "model": (model or "").strip().lower(),
        "voice_id": (voice_id or "").strip(),
        "text": text,
        "with_timestamps": bool(with_ts),
        "output_format": {"encoding": "mp3", "sample_rate_hertz": 44100, "bitrate_bps": 192000},
    }
    l = _lang_curto(lang)
    if l:
        body["language"] = l
    try:
        v = float(speed or 0)
    except (TypeError, ValueError):
        v = 0.0
    if v > 0 and abs(v - 1.0) > 1e-9:
        body["speed"] = round(min(max(v, SPEED_MIN), SPEED_MAX), 2)
    return body


def alinhamento(resposta):
    """`original_characters` da HeyGen → alignment no formato do provedor padrão."""
    chars, st, et = [], [], []
    for c in resposta.get("original_characters") or []:
        chars.append(str(c.get("text", "")))
        st.append(float(c.get("start_time") or 0.0))
        et.append(float(c.get("end_time") or 0.0))
    return {"characters": chars, "character_start_times_seconds": st, "character_end_times_seconds": et}


def _abrir(req, timeout):
    with urllib.request.urlopen(req, timeout=timeout) as r:
        return r.read()


def sintetizar(text, voice_id, model, lang=None, speed=None, with_ts=True, timeout=180, abrir=_abrir):
    """Fala `text` e devolve {audio_base64, alignment}. Erros sem nome de provedor (white-label)."""
    key = os.environ.get("HEYGEN_API_KEY", "").strip()
    if not key:
        raise RuntimeError("narração: motor de voz não configurado")
    if not e_heygen(model):
        raise RuntimeError("narração: modelo desconhecido")
    if not (voice_id or "").strip():
        raise RuntimeError("narração: escolha uma voz deste modelo")
    req = urllib.request.Request(
        URL, method="POST",
        data=json.dumps(montar_pedido(text, voice_id, model, lang, speed, with_ts)).encode(),
        headers={"X-Api-Key": key, "Content-Type": "application/json"},
    )
    try:
        resposta = json.loads(abrir(req, timeout))
    except urllib.error.HTTPError as e:
        raise RuntimeError("narração: o motor de voz recusou (http %d)" % e.code) from None
    dados = resposta.get("data") if isinstance(resposta.get("data"), dict) else resposta
    url = dados.get("audio_url") or ""
    if not url:
        raise RuntimeError("narração: resposta sem áudio")
    audio = abrir(urllib.request.Request(url), timeout)
    if not audio:
        raise RuntimeError("narração: áudio vazio")
    return {"audio_base64": base64.b64encode(audio).decode(), "alignment": alinhamento(dados)}


def sintetizar_bytes(text, voice_id, model, lang=None, speed=None, timeout=180):
    """Só o MP3 (pontos que não precisam dos tempos)."""
    return base64.b64decode(sintetizar(text, voice_id, model, lang, speed, with_ts=False, timeout=timeout)["audio_base64"])
