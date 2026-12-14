"""escuta-service — confere se a narração gerada diz o que o roteiro manda (2026-12-12).

A IA de voz às vezes lê uma frase em inglês, corta o fim ou troca palavra. Ninguém percebe sem
ouvir, e a peça sai paga e errada. Aqui o Whisper (faster-whisper, CPU, modelo embutido na
imagem) transcreve o áudio e `conferencia.avaliar` compara com o texto.

POST /conferir  {audio_url, texto, idioma?, prazo_s?} → {ok, nota, motivo, idioma, prob_idioma, ouvido, segundos}
GET  /health    → {ok, modelo}
Todo POST exige X-Service-Token == ESCUTA_SERVICE_TOKEN (sem token o processo nem sobe).
Só baixa áudio do nosso storage (ESCUTA_MEDIA_HOSTS) — nada de URL arbitrária (anti-SSRF).
"""
import hmac
import ipaddress
import json
import os
import socket
import tempfile
import threading
import time
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlparse

from conferencia import avaliar, trechos_estrangeiros

TOKEN = os.environ.get("ESCUTA_SERVICE_TOKEN", "")
MODELO = os.environ.get("ESCUTA_MODELO", "small")
PASTA_MODELOS = os.environ.get("ESCUTA_MODELOS", "/models")
HOSTS = {h.strip().lower() for h in os.environ.get("ESCUTA_MEDIA_HOSTS", "s3.example.com,media.example.com").split(",") if h.strip()}
MAX_BYTES = 40 * 1024 * 1024
MAX_TEXTO = 8000
# Duas transcrições ao mesmo tempo no máximo: cada uma usa vários núcleos; mais que isso só
# disputa CPU com o ffmpeg e todas ficam lentas.
VAGAS = threading.BoundedSemaphore(int(os.environ.get("ESCUTA_CONCORRENCIA", "2")))
# PRAZOS (2026-12-13): o cliente do engine (engine/internal/provider/escuta) desiste em 90 s. O
# serviço tem de desistir ANTES, senão continua gastando CPU numa resposta que ninguém mais espera.
#   PRAZO_TOTAL  — teto de uma conferência, da chegada do pedido até a resposta (< 90 s do cliente).
#   ESPERA_VAGA  — quanto o pedido espera por uma vaga de transcrição; sem vaga, devolve 503 na hora
#                  (o engine entrega a narração sem conferir) em vez de ficar na fila sem prazo.
PRAZO_TOTAL = float(os.environ.get("ESCUTA_PRAZO_S", "75"))
ESPERA_VAGA = float(os.environ.get("ESCUTA_ESPERA_VAGA_S", "15"))


class SemVaga(Exception):
    """Todas as vagas de transcrição ocupadas durante toda a espera permitida."""


class PrazoEsgotado(Exception):
    """A conferência passou do prazo; o cliente já desistiu (ou está prestes a)."""


class Prazo:
    """Relógio de uma conferência: quanto falta e se já passou. `agora` injetável nos testes."""

    def __init__(self, total, agora=time.monotonic):
        self._agora = agora
        self._fim = agora() + total

    def restante(self):
        return self._fim - self._agora()

    def conferir(self, etapa):
        if self.restante() <= 0:
            raise PrazoEsgotado(f"prazo esgotado em {etapa}")

_modelo = None
_modelo_lock = threading.Lock()


def modelo():
    global _modelo
    with _modelo_lock:
        if _modelo is None:
            from faster_whisper import WhisperModel
            _modelo = WhisperModel(MODELO, device="cpu", compute_type="int8", download_root=PASTA_MODELOS,
                                   cpu_threads=int(os.environ.get("ESCUTA_THREADS", "4")))
        return _modelo


def _ip_publico(host):
    for info in socket.getaddrinfo(host, None):
        ip = ipaddress.ip_address(info[4][0])
        if ip.is_private or ip.is_loopback or ip.is_link_local or ip.is_reserved or ip.is_multicast:
            return False
    return True


def baixar(url, destino, timeout=60, prazo=None):
    u = urlparse(url)
    if u.scheme != "https" or (u.hostname or "").lower() not in HOSTS:
        raise ValueError("audio_url fora do storage permitido")
    if not _ip_publico(u.hostname):
        raise ValueError("audio_url resolve para endereço interno")
    req = urllib.request.Request(url, headers={"User-Agent": "reachyn-escuta/1.0"})
    with urllib.request.urlopen(req, timeout=max(1.0, min(timeout, prazo.restante()) if prazo else timeout)) as r, open(destino, "wb") as f:
        total = 0
        while True:
            bloco = r.read(1 << 16)
            if not bloco:
                break
            total += len(bloco)
            if prazo:
                prazo.conferir("download")
            if total > MAX_BYTES:
                raise ValueError("áudio grande demais")
            f.write(bloco)


def _frases(segmentos):
    """Agrupa as palavras (com tempo) em frases pela pontuação final."""
    frases, atual = [], []
    for s in segmentos:
        for w in (s.words or []):
            atual.append(w)
            if w.word.strip()[-1:] in ".!?":
                frases.append(atual)
                atual = []
    if atual:
        frases.append(atual)
    return frases


def pegar_vaga(espera, vagas=None):
    """Espera uma vaga de transcrição por no máximo `espera` s; sem vaga, SemVaga."""
    vagas = vagas or VAGAS
    if not vagas.acquire(timeout=max(0.0, espera)):
        raise SemVaga("sem vaga de transcrição")
    return vagas


def conferir(audio_url, texto, idioma, prazo_s=None):
    from faster_whisper import decode_audio
    esperado = (idioma or "pt").split("-")[0].lower()
    prazo = Prazo(min(PRAZO_TOTAL, prazo_s) if prazo_s else PRAZO_TOTAL)
    t0 = time.monotonic()
    # 1) Vaga ANTES do download: pedido sem vaga não baixa nada nem fica na fila sem prazo.
    vagas = pegar_vaga(min(ESPERA_VAGA, prazo.restante()))
    t_vaga = time.monotonic()
    espera_vaga = t_vaga - t0
    try:
        with tempfile.NamedTemporaryFile(suffix=".audio") as tmp:
            # 2) Download dentro do prazo restante.
            baixar(audio_url, tmp.name, prazo=prazo)
            t_baixou = time.monotonic()
            prazo.conferir("download")
            # 3) Transcrição; o prazo é conferido entre as etapas (o Whisper em si não é interrompível).
            m = modelo()
            audio = decode_audio(tmp.name, sampling_rate=16000)
            prazo.conferir("decodificação")
            idioma_total, prob_total, _ = m.detect_language(audio)
            prazo.conferir("detecção de idioma")
            segs, _ = m.transcribe(audio, language=esperado, beam_size=1, vad_filter=True,
                                   condition_on_previous_text=False, word_timestamps=True)
            segs = list(segs)
            prazo.conferir("transcrição")
            frases = []
            for fr in _frases(segs):
                prazo.conferir("frases")
                a, b = fr[0].start, fr[-1].end
                if b - a < 0.8:
                    continue
                lg, pr, _ = m.detect_language(audio[int(a * 16000):int(b * 16000)])
                frases.append({"inicio": round(a, 1), "fim": round(b, 1), "idioma": lg, "prob": round(pr, 3),
                               "texto": "".join(w.word for w in fr).strip()})
            t_fim = time.monotonic()
    finally:
        vagas.release()
    ouvido = " ".join(s.text.strip() for s in segs)
    r = avaliar(texto, ouvido, esperado, idioma_total, prob_total)
    fora = trechos_estrangeiros(frases, esperado)
    if r["ok"] and fora:
        f = fora[0]
        r.update({"ok": False, "motivo": f"trecho em {f['idioma']} aos {f['inicio']:.1f}s"})
    # Espera, download e transcrição medidos SEPARADOS: "lento" pode ser fila, rede ou Whisper.
    medidas = {"espera_vaga": round(espera_vaga, 2), "download": round(t_baixou - t_vaga, 2),
               "transcricao": round(t_fim - t_baixou, 2)}
    print(f"escuta: conferido espera_vaga={medidas['espera_vaga']}s download={medidas['download']}s "
          f"transcricao={medidas['transcricao']}s total={time.monotonic() - t0:.2f}s", flush=True)
    r.update({"idioma": idioma_total, "prob_idioma": round(prob_total, 3), "ouvido": ouvido[:MAX_TEXTO],
              "trechos_estrangeiros": fora, "segundos": round(time.monotonic() - t0, 2), "medidas": medidas})
    return r


class Handler(BaseHTTPRequestHandler):
    def log_message(self, fmt, *args):  # sem eco de URL/texto no log
        pass

    def _responder(self, code, data):
        body = json.dumps(data, ensure_ascii=False).encode()
        self.send_response(code)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.path == "/health":
            self._responder(200, {"ok": True, "modelo": MODELO})
            return
        self._responder(404, {"error": "not found"})

    def do_POST(self):
        if not hmac.compare_digest(self.headers.get("X-Service-Token", ""), TOKEN):
            self._responder(401, {"error": "unauthorized"})
            return
        if self.path != "/conferir":
            self._responder(404, {"error": "not found"})
            return
        try:
            n = int(self.headers.get("Content-Length", 0))
            if n <= 0 or n > 64 * 1024:
                raise ValueError("corpo inválido")
            body = json.loads(self.rfile.read(n))
            url, texto = str(body.get("audio_url") or ""), str(body.get("texto") or "")[:MAX_TEXTO]
            if not url or not texto.strip():
                raise ValueError("audio_url e texto são obrigatórios")
            try:
                prazo_s = float(body.get("prazo_s") or 0) or None  # prazo do cliente, quando ele informa
            except (TypeError, ValueError):
                prazo_s = None
            self._responder(200, conferir(url, texto, str(body.get("idioma") or "pt"), prazo_s))
        except SemVaga as e:
            print(f"escuta: recusado — {e}", flush=True)
            self._responder(503, {"error": str(e)})
        except PrazoEsgotado as e:
            print(f"escuta: desistiu — {e}", flush=True)
            self._responder(504, {"error": str(e)})
        except ValueError as e:
            self._responder(400, {"error": str(e)[:200]})
        except Exception as e:  # noqa: BLE001 — o chamador trata como "não conferido"
            self._responder(500, {"error": str(e)[:200]})


if __name__ == "__main__":
    if not TOKEN:
        raise SystemExit("ESCUTA_SERVICE_TOKEN obrigatório — o serviço não sobe aberto")
    threading.Thread(target=modelo, daemon=True).start()  # carrega o modelo já na subida
    ThreadingHTTPServer(("0.0.0.0", 3990), Handler).serve_forever()
