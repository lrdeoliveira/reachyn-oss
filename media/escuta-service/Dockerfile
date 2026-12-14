# escuta-service — Whisper (faster-whisper, CPU int8) que confere a narração contra o roteiro.
# Self-contained (GUIDELINE 12): o modelo é baixado no BUILD e vive na imagem, não no disco.
FROM python:3.14-slim

WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir --upgrade pip setuptools wheel && pip install --no-cache-dir -r requirements.txt

# AUD-017: não-root. O usuário nasce ANTES do download: o modelo já é gravado como dele (um
# `chown -R` depois duplicava a camada de ~460 MB — a imagem ia de ~1 GB para 2,7 GB).
RUN useradd -r -u 1001 -m -d /home/appuser appuser && mkdir -p /models && chown appuser:appuser /models /app
USER appuser

ARG ESCUTA_MODELO=small
ENV ESCUTA_MODELO=${ESCUTA_MODELO} ESCUTA_MODELOS=/models HF_HUB_DISABLE_TELEMETRY=1
RUN python -c "from faster_whisper import WhisperModel; WhisperModel('${ESCUTA_MODELO}', device='cpu', compute_type='int8', download_root='/models')"
# Depois do build não fala com o Hub (o modelo já está na imagem).
ENV HF_HUB_OFFLINE=1

COPY --chown=appuser:appuser conferencia.py server.py ./

EXPOSE 3990
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
  CMD python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:3990/health', timeout=4)"
CMD ["python", "server.py"]
