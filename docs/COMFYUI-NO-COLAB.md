# ComfyUI no Google Colab

O engine gera imagem, vídeo, música e upscale num servidor ComfyUI opcional, apontado pela variável `COMFY_URL` do `.env`. Este guia mostra como usar uma GPU do Google Colab como esse servidor, para rodar modelos que não cabem na sua máquina, sem deixar nada aberto na internet.

```
engine (Docker)  ──COMFY_URL──►  túnel ssh na sua máquina (127.0.0.1:8189)
                                        │  colab ssh --proxy-mode
                                        ▼
                              VM do Colab: ComfyUI em 127.0.0.1:8188 (GPU)
```

O ComfyUI escuta só no loopback da VM. O único caminho até ele é o túnel ssh aberto pela sua conta Google, e o túnel escuta só na sua máquina.

Os scripts ficam em `scripts/comfy-colab/`:

| Arquivo | Onde roda | O que faz |
|---|---|---|
| `subir.sh [GPU] [--sem-drive]` | sua máquina | cria a sessão, monta o Drive, instala o ComfyUI, começa a baixar os modelos e abre o túnel |
| `desligar.sh [--todas]` | sua máquina | fecha o túnel e encerra a VM (para de gastar unidades) |
| `modelos.sh status \| buscar \| nome \| <pacote>` | sua máquina | acompanha e dispara downloads na VM |
| `bootstrap.sh` | VM | instala o ComfyUI e os nós básicos e sobe o servidor |
| `modelos.py` + `modelos.txt` | VM | baixa os modelos por pacote |

## 1. Pré-requisitos

- Conta Google com Colab. GPU dedicada (L4, A100, G4) consome **unidades de computação** do Colab Pro ou Pay As You Go, inclusive com a sessão parada. A T4 grátis serve para testar, mas não aguenta os modelos maiores.
- Google Drive com espaço livre, se quiser guardar os modelos entre sessões (o pacote `tudo` passa de 200 GB).
- Na sua máquina: `ssh`, `curl`, `python3` e o CLI oficial do Colab:

```sh
uv tool install google-colab-cli     # ou: pipx install google-colab-cli
colab --help                         # o primeiro comando real abre o navegador para autorizar a conta
```

## 2. Subir o ComfyUI

```sh
./scripts/comfy-colab/subir.sh            # GPU L4 (24 GB) e pacote "imagem"
```

O script:

1. cria a sessão `comfy` na GPU pedida (ou reaproveita a que já existe);
2. monta o Google Drive em `/content/drive`. Na primeira vez de cada sessão, abre a página de autorização do Google;
3. envia `bootstrap.sh`, `modelos.py` e `modelos.txt`, instala o ComfyUI com os nós ComfyUI-Manager, VideoHelperSuite, KJNodes e GGUF e começa a baixar os modelos em segundo plano;
4. abre o túnel `127.0.0.1:8189 → VM 127.0.0.1:8188` e testa `/system_stats`.

A instalação leva cerca de 3 minutos. Os modelos levam mais: acompanhe com `./scripts/comfy-colab/modelos.sh status`.

Opções:

| Variável ou argumento | Padrão | Uso |
|---|---|---|
| 1º argumento | `L4` | GPU: `T4`, `L4`, `A100`, `H100`, `G4` (o que a sua conta oferecer) |
| `--sem-drive` | | não monta o Drive: tudo fica no disco da VM e some ao desligar |
| `COLAB_COMFY_PACKS` | `imagem` | pacotes do `modelos.txt`: `imagem`, `video`, `h3`, `3d`, `audio`, `apoio`, `tudo` ou `nenhum` |
| `COLAB_COMFY_PORT` | `8189` | porta local do túnel |
| `COLAB_COMFY_BIND` | `127.0.0.1` | endereço local do túnel (ver a seção 3 para Linux). `0.0.0.0` é recusado |
| `COLAB_COMFY_SESSION` | `comfy` | nome da sessão no Colab |
| `COLAB_HF_TOKEN_FILE` | `~/.config/comfy-colab/hf-token` | token de leitura do Hugging Face, para repositórios com licença a aceitar. Vai como arquivo, nunca na linha de comando |
| `COLAB_COMFY_SAVE_DRIVE=0` | | baixa só no disco da VM mesmo com o Drive montado |

Exemplo: `COLAB_COMFY_PACKS="imagem video" ./scripts/comfy-colab/subir.sh A100`.

## 3. Ligar o engine ao túnel

No `.env`, aponte o `COMFY_URL` para o túnel visto de dentro do contêiner do engine e recrie o engine (`docker compose up -d engine`):

| Onde o Docker roda | `COMFY_URL` | Túnel |
|---|---|---|
| Docker Desktop (macOS, Windows) | `http://host.docker.internal:8189` | padrão (`127.0.0.1`) |
| Linux | `http://host.docker.internal:8189` | `COLAB_COMFY_BIND` = IP do `docker0` |
| Engine fora do Docker | `http://127.0.0.1:8189` | padrão |

No Linux, o `host.docker.internal` do compose aponta para o IP do `docker0` (`host-gateway`), e um túnel preso em `127.0.0.1` não atende nesse endereço. Suba o túnel no IP da ponte:

```sh
COLAB_COMFY_BIND=$(docker network inspect bridge -f '{{(index .IPAM.Config 0).Gateway}}') \
  ./scripts/comfy-colab/subir.sh
```

Use o mesmo `COLAB_COMFY_BIND` no `desligar.sh`. Se houver firewall no host (ufw, nftables), libere a porta 8189 vinda das redes do Docker. Nunca use `0.0.0.0`: o ComfyUI não tem autenticação, e quem alcançasse a porta usaria a sua GPU.

Para conferir:

```sh
docker compose exec engine wget -qO- http://host.docker.internal:8189/system_stats | head -c 200
```

Na tela, a luz do servidor local (`GET /api/comfy/health`) fica verde quando o ComfyUI responde e o modelo configurado está instalado. Um ComfyUI recém-aberto, ainda sem modelos, aparece de pé mas sem o modelo; espere o download terminar.

## 4. Cadastrar os modelos no catálogo

O seletor só mostra o que está na tabela `gen_models` (ver [CONECTAR-MODELOS-PAGOS.md](CONECTAR-MODELOS-PAGOS.md)). Em `/admin`, em Modelos de geração, crie uma linha por fluxo com `provider` = `comfy` e o nome do fluxo em `provider_model_id`, e ative. Modelos com `provider` `comfy` só aparecem para o operador (`GenModel::SO_OPERADOR`): a máquina é uma só, com uma fila só, e pode estar desligada.

Fluxos que o engine sabe montar e o pacote que traz os arquivos de cada um:

| `kind` | `provider_model_id` | Pacote | GPU |
|---|---|---|---|
| image | `zimage-t2i`, `zimage-hires`, `zimage-composicao` | `imagem` | L4 |
| image | `sdxl-t2i`, `sdxl-refine`, `sd15-t2i` (aceitam `@arquivo` para trocar o checkpoint, ex.: `sd15-t2i@dreamshaper_8.safetensors`) | `imagem` | T4 ou L4 |
| image | `qwen21-t2i`, `qwen21-edit` | `imagem` | A100 ou G4 |
| image (upscale) | `seedvr2-2x` | `video` | L4 |
| video | qualquer outro nome = prévia Wan 2.2 5B (3 s) | `video` | L4 |
| video | `wan14-i2v` | `video` | A100 ou G4 |
| video | `h3-i2v`, `pika-h3-flex` | `h3` | G4 |
| audio | `yue2` | `audio` | L4 |

Alguns fluxos (`sdxl-pose`, `sdxl-inpaint`, `rosto-mao`, `depth-map`) pedem arquivos que não estão em nenhum pacote, como ControlNets e o SAM. Antes de cadastrar, confira o nome exato em `http://127.0.0.1:8189/object_info` ou baixe o arquivo com `modelos.sh nome <arquivo>`. Se faltar arquivo, o ComfyUI recusa o pedido e o engine repete a mensagem dele, que diz qual arquivo falta.

Os nomes de arquivo padrão podem ser trocados por variáveis do engine sem rebuild: `COMFY_CKPT` (SDXL), `COMFY_LORA`, `COMFY_QWEN_LORA`, `COMFY_YUE2_CKPT` (no `.env.example`), além de `COMFY_ZIMAGE_UNET`, `COMFY_ZIMAGE_CLIP`, `COMFY_ZIMAGE_VAE`, `COMFY_SD15_CKPT` e `COMFY_QWEN21_UNET`, `COMFY_QWEN21_CLIP`, `COMFY_QWEN21_VAE`.

## 5. Modelos e o Drive

- **Lista:** `modelos.txt`, uma linha por arquivo. Sem link, o nome é resolvido no índice dos fluxos prontos do próprio ComfyUI (pasta e link oficiais). Com pasta e link, baixa do link e grava com o nome da linha.
- **Mais modelos:** `./scripts/comfy-colab/modelos.sh buscar flux` lista os nomes do índice, e `modelos.sh nome <arquivo>` baixa um avulso. Para ele vir sempre, acrescente a linha no `modelos.txt`.
- **Com o Drive montado:** cada modelo baixa primeiro no disco da VM e depois é movido para `MyDrive/ComfyUI/models/<pasta>`, um de cada vez, esperando haver espaço para o cache do Drive. Na sessão seguinte ele já está lá e não é baixado de novo. `output`, `input` e `user` (fluxos salvos) também ficam em `MyDrive/ComfyUI/`.
- **Sem o Drive:** tudo fica no disco da VM (cerca de 235 GB na L4) e some quando a sessão termina.
- O ComfyUI só lê as pastas do Drive quando sobe. Um modelo que cai numa pasta nova só aparece na próxima sessão; por isso o bootstrap cria antes, no Drive, uma pasta para cada tipo de modelo.
- **Licenças:** vários modelos (H3, Qwen, FLUX, LTX e outros) têm termos próprios. Confira antes de uso comercial.

## 6. Desligar

```sh
./scripts/comfy-colab/desligar.sh          # fecha o túnel e encerra a sessão "comfy"
./scripts/comfy-colab/desligar.sh --todas  # também as sessões abertas pelo navegador
colab usage                                # saldo e gasto por hora
```

Sessão ligada gasta unidades mesmo sem gerar nada. Com o Colab desligado, o engine segue funcionando: os modelos `comfy` falham com erro claro, e os da nuvem não são afetados.

## 7. Pelo navegador, sem terminal

Depois de um `subir.sh` com o Drive montado, os três scripts ficam em `MyDrive/ComfyUI/colab/`. Num notebook novo do Colab, com GPU no ambiente de execução:

```python
PACOTES = "imagem"  #@param {type:"string"}
from google.colab import drive
drive.mount('/content/drive')
!cp /content/drive/MyDrive/ComfyUI/colab/bootstrap.sh /content/drive/MyDrive/ComfyUI/colab/modelos.py /content/drive/MyDrive/ComfyUI/colab/modelos.txt /content/
!bash /content/bootstrap.sh $PACOTES
```

```python
from google.colab import output
output.serve_kernel_port_as_window(8188, anchor_text="Abrir o ComfyUI")
```

Assim o ComfyUI abre num endereço do Colab que só a sua conta Google acessa. Serve para usar o ComfyUI na tela dele. O engine não alcança esse endereço; para gerar pelo Reachyn, use o túnel da seção 2.

## 8. Cuidados

- O runtime aceita **uma** conexão ssh por vez, e o túnel ocupa essa vaga. Por isso o `modelos.sh` usa `colab exec`. Para outro comando na VM com o túnel aberto: `echo '!nvidia-smi' | colab exec -s comfy`.
- Não rode dois `colab exec` ao mesmo tempo na mesma sessão: o núcleo executa um por vez e o segundo fica preso na fila.
- O `subir.sh` derruba o túnel antigo antes do bootstrap (senão a conexão ssh é recusada) e abre um novo no fim. Se o túnel cair, rode o `subir.sh` de novo: ele reaproveita a sessão e o que já estiver instalado.
- A primeira geração de cada modelo é lenta (carga para a GPU, mais lenta ainda vindo do Drive). As seguintes são rápidas.
- A G4 sai de uma fila dinâmica: em horário de pico o Colab pode recusar a sessão. Nesse caso, suba na L4.
- O `COMFY_URL` aponta para uma única máquina. O cancelamento de gerações (`POST /v1/comfy/interrupt`) interrompe o que estiver rodando nela.
