# ffmpeg-service — micro HTTP de mídia (ffmpeg/ffprobe/yt-dlp + persist Scality).
# Serviço de mídia do Reachyn, empacotado para dentro do stack do Reachyn.
FROM python:3.14-slim

RUN apt-get update && apt-get install -y --no-install-recommends \
      ffmpeg \
      fonts-liberation \
      fonts-dejavu-core \
      fonts-noto-core \
      ca-certificates \
 && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY requirements.txt .
# pip/setuptools/wheel da base vêm defasados (CVE-2024-6345/CVE-2025-47273 no setuptools,
# CVE-2026-24049 no wheel) — atualiza ANTES de instalar as deps.
RUN pip install --no-cache-dir --upgrade pip setuptools wheel  && pip install --no-cache-dir -r requirements.txt

# 🔊 Som local grátis (som_local.py): earshot v1.0.0 (MIT), do GitHub, preso no COMMIT e conferido
# pelo sha256 do arquivo. Não usar `pip install earshot`: no PyPI esse nome é OUTRO pacote.
# As dependências dele estão com versão fixa no requirements.txt. Atualizar = trocar commit + hash.
ARG EARSHOT_COMMIT=7a7f7c5c70d4a763a1eca4b3666af7c77e313f97
ARG EARSHOT_SHA256=136763a49f1ad0c9d11ee3f4db8cd9afb0d838ce71366cd88e68943cadd31efa
RUN python -c "import urllib.request; urllib.request.urlretrieve('https://github.com/Leonxlnx/earshot/archive/${EARSHOT_COMMIT}.tar.gz', '/tmp/earshot.tgz')" \
 && echo "${EARSHOT_SHA256}  /tmp/earshot.tgz" | sha256sum -c - \
 && pip install --no-cache-dir --no-deps /tmp/earshot.tgz \
 && rm -f /tmp/earshot.tgz
# O numba guarda o que compila; o site-packages não é gravável pelo appuser.
ENV NUMBA_CACHE_DIR=/tmp/numba

COPY server.py pronuncia.py mixagem.py legendas_ass.py cenas_cortes.py voz_heygen.py corte_bruto.py ritmo.py som_local.py ./

# AUD-017: rodar como usuário não-root.
# O serviço escreve em MEDIA_BASE (/srv/reachyn-media/{videos,audio}) e em /tmp (scratch ffmpeg),
# então criamos o usuário e damos posse desses diretórios ANTES do USER.
# CONFERIR: se MEDIA_BASE for um bind mount/volume montado em runtime, o dono no host precisa
# bater com o UID do appuser (1001) OU o mount precisa ser gravável por ele.
RUN useradd -r -u 1001 -m -d /home/appuser appuser \
 && mkdir -p /srv/reachyn-media/videos /srv/reachyn-media/audio \
 && chown -R appuser:appuser /srv/reachyn-media /app
USER appuser

EXPOSE 7788
HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
  CMD python -c "import urllib.request;urllib.request.urlopen('http://127.0.0.1:7788/health',timeout=4)" || exit 1
CMD ["python", "server.py"]
