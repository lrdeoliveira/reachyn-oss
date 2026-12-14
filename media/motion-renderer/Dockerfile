FROM node:22-bookworm-slim

RUN apt-get update && apt-get install -y --no-install-recommends \
    chromium ffmpeg fonts-liberation fonts-dejavu-core \
  && rm -rf /var/lib/apt/lists/*

ENV PUPPETEER_SKIP_CHROMIUM_DOWNLOAD=true \
    MIRA_CHROME=/usr/bin/chromium \
    PORT=3985

WORKDIR /app
COPY package.json ./
RUN npm install --omit=dev --ignore-scripts
COPY templates.mjs cenas3d.mjs cidades.json server.mjs ./

RUN useradd -m -u 1001 appuser && chown -R appuser:appuser /app
USER appuser

EXPOSE 3985
CMD ["node", "server.mjs"]
