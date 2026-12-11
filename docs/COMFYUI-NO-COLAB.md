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
| `controle.py` | sua máquina | serviço do botão ☁️ Colab da tela: liga, desliga e informa o status (seção 7) |

Dá para usar só pelo terminal (seções 2 a 6) ou ligar e desligar por um botão na tela do Reachyn (seção 7).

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

## 7. Botão de ligar e desligar na tela

Com o controle configurado, o operador vê na barra lateral um cartão **☁️ Colab** com:

- uma bolinha de status: desligado, ligando…, pronto, desligando…, caiu, aberta fora do Reachyn ou controle sem conexão;
- a placa da sessão (`L4`, `Turbo G4`...) e o saldo de unidades com o gasto por hora;
- **⏻**, que liga ou desliga;
- **⚡ Turbo**, que liga numa GPU maior. Com a sessão ligada noutra placa, ele troca de placa: encerra a sessão atual e cria outra.

Quem não é operador não vê o cartão, e o console recusa o comando (403). Sem `COMFY_CONTROL_URL`, o cartão não aparece para ninguém.

### 7.1 Como as peças se ligam

```
tela (ChaveColab, só operador)
  │  POST /api/comfy/server/start?gpu=G4         (sessão do console, só operador, 10 por minuto)
  ▼
console  ──►  engine: POST /v1/comfy/server/start?gpu=G4   (X-Admin-Token)
                │   COMFY_CONTROL_URL + X-Control-Token
                ▼
          controle.py na máquina com o `colab` autorizado (127.0.0.1:8191)
                │   roda subir.sh G4 / desligar.sh
                ▼
          sessão do Colab + túnel do ComfyUI (127.0.0.1:8189)  ◄── COMFY_URL do engine
```

| Peça | Arquivo | Função |
|---|---|---|
| Tela | `web/components/ChaveColab.tsx`, `web/lib/maquina.tsx` | mostra o status (a cada 30 s parado, a cada 8 s ligando) e manda o comando; quando o Colab fica pronto, as telas recarregam a lista de modelos |
| Console | `GenerateController::comfyServer` e `comfyServerAction` | só operador; registra `comfy.server.start`/`stop` na auditoria; repassa ao engine |
| Engine | `engine/internal/api/comfyserver.go` | repassa ao controle com o token; só deixa passar `start`, `stop` e placas `T4`, `L4`, `A100`, `H100`, `G4` |
| Controle | `scripts/comfy-colab/controle.py` | roda `subir.sh` e `desligar.sh` em segundo plano e responde o status, lendo `colab sessions` e `colab usage` |

O engine não guarda estado: o status vem sempre do controle. Se o controle ou o túnel caírem, a tela mostra "controle sem conexão" e trava os botões; as gerações pela nuvem não são afetadas.

### 7.2 Montar com tudo na mesma máquina

É o caminho mais simples: o Reachyn (Docker) e o controle rodam no mesmo computador, que tem o `colab` autorizado.

**1. Autorize o `colab`** com o mesmo usuário que vai rodar o controle. O primeiro comando abre o navegador para o login do Google, e o login fica guardado:

```sh
uv tool install google-colab-cli
colab sessions
```

**2. Crie o token** (32+ caracteres, só o seu usuário lê):

```sh
mkdir -p ~/.config/comfy-colab
(umask 077; openssl rand -hex 32 > ~/.config/comfy-colab/token)
```

**3. Suba o controle** e deixe a janela aberta, por enquanto:

```sh
# macOS ou Windows (Docker Desktop):
python3 scripts/comfy-colab/controle.py

# Linux: controle e túnel no IP do docker0, para o contêiner do engine alcançar (seção 3)
PONTE=$(docker network inspect bridge -f '{{(index .IPAM.Config 0).Gateway}}')
COMFY_CONTROL_HOST=$PONTE COLAB_COMFY_BIND=$PONTE python3 scripts/comfy-colab/controle.py
```

Ele escreve `controle do Colab em http://127.0.0.1:8191`. O controle se recusa a subir em `0.0.0.0` e sem o arquivo de token.

**4. Teste o controle** em outro terminal (no Linux, troque `127.0.0.1` pelo IP da ponte):

```sh
curl -s http://127.0.0.1:8191/status                                                   # {"error": "forbidden"}
curl -s -H "X-Control-Token: $(cat ~/.config/comfy-colab/token)" http://127.0.0.1:8191/status
# {"service": "inactive", "ready": false, "checkpoints": [], "units": 123.4, "units_rate": 0.0}
```

**5. Aponte o engine** no `.env` e recrie o engine (`docker compose up -d engine`):

```sh
COMFY_URL=http://host.docker.internal:8189
COMFY_CONTROL_URL=http://host.docker.internal:8191
COMFY_CONTROL_TOKEN=<o conteúdo de ~/.config/comfy-colab/token>
```

Confira de dentro do contêiner:

```sh
docker compose exec engine sh -c 'wget -qO- --header "X-Control-Token: $COMFY_CONTROL_TOKEN" "$COMFY_CONTROL_URL/status"'
```

**6. Use a tela.** Entre como operador: o cartão ☁️ Colab aparece na barra lateral, em "desligado". Clique em ⏻. Em uns 3 minutos ele passa de "ligando…" a "pronto", e os modelos `comfy` cadastrados (seção 4) passam a gerar. O andamento detalhado fica em `~/.config/comfy-colab/colab.log`. Para desligar, clique em ⏻ de novo.

**7. Deixe o controle como serviço**, para subir sozinho com a máquina.

macOS (launchd), em `~/Library/LaunchAgents/local.comfy-colab-control.plist`. Troque `/CAMINHO/DO/REPO` e `/Users/voce`:

```xml
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>Label</key><string>local.comfy-colab-control</string>
  <key>ProgramArguments</key><array>
    <string>/usr/bin/python3</string><string>/CAMINHO/DO/REPO/scripts/comfy-colab/controle.py</string>
  </array>
  <key>RunAtLoad</key><true/>
  <key>KeepAlive</key><true/>
  <key>StandardOutPath</key><string>/Users/voce/.config/comfy-colab/controle.log</string>
  <key>StandardErrorPath</key><string>/Users/voce/.config/comfy-colab/controle.log</string>
</dict></plist>
```

```sh
launchctl bootstrap gui/$(id -u) ~/Library/LaunchAgents/local.comfy-colab-control.plist
```

Linux (systemd de usuário), em `~/.config/systemd/user/comfy-colab-control.service`. Troque o caminho e o IP da ponte:

```ini
[Unit]
Description=Controle do ComfyUI no Colab (Reachyn)

[Service]
Environment=COMFY_CONTROL_HOST=172.17.0.1
Environment=COLAB_COMFY_BIND=172.17.0.1
ExecStart=/usr/bin/python3 /CAMINHO/DO/REPO/scripts/comfy-colab/controle.py
Restart=on-failure

[Install]
WantedBy=default.target
```

```sh
systemctl --user daemon-reload && systemctl --user enable --now comfy-colab-control
loginctl enable-linger "$USER"   # continua rodando sem sessão aberta
```

### 7.3 Reachyn num servidor e o `colab` no seu computador

Quando o Reachyn roda num servidor e o `colab` está autorizado no seu computador, o controle e o túnel do ComfyUI rodam no computador e chegam ao servidor por um **túnel reverso ssh**. Só o servidor enxerga as portas, e só pela ponte do Docker.

1. No servidor, em `/etc/ssh/sshd_config`, permita que o cliente escolha o endereço do túnel reverso e recarregue o sshd:

   ```
   GatewayPorts clientspecified
   ```

2. No computador, com o controle rodando como na seção 7.2 (passos 1 a 4, endereço `127.0.0.1`), abra o túnel reverso para o IP do `docker0` **do servidor**:

   ```sh
   ssh -N -o ServerAliveInterval=20 -o ExitOnForwardFailure=yes \
     -R 172.17.0.1:18191:127.0.0.1:8191 \
     -R 172.17.0.1:18189:127.0.0.1:8189 \
     usuario@seu-servidor
   ```

   Para ficar de pé sozinho, rode isso como serviço (launchd ou systemd, como no passo 7) ou use `autossh`.

3. No `.env` do servidor, recrie o engine com:

   ```sh
   COMFY_URL=http://host.docker.internal:18189
   COMFY_CONTROL_URL=http://host.docker.internal:18191
   COMFY_CONTROL_TOKEN=<o mesmo token do computador>
   ```

4. Confira que as portas **não** estão abertas para a internet: no servidor, `ss -ltn | grep -E ':(18189|18191) '` deve mostrar só `172.17.0.1`, nunca `0.0.0.0`. Se houver firewall, libere 18189 e 18191 apenas vindas das redes do Docker.

Com o computador desligado ou dormindo, a tela mostra "controle sem conexão" e os modelos `comfy` falham com erro claro. O resto do Reachyn segue normal.

### 7.4 Variáveis do controle

| Variável | Padrão | Uso |
|---|---|---|
| `COMFY_CONTROL_HOST` | `127.0.0.1` | endereço em que o controle escuta (`0.0.0.0` é recusado) |
| `COMFY_CONTROL_PORT` | `8191` | porta do controle |
| `COMFY_CONTROL_TOKEN_FILE` | `~/.config/comfy-colab/token` | arquivo do token (32+ caracteres) |
| `COMFY_CONTROL_LOG` | `~/.config/comfy-colab/colab.log` | saída do `subir.sh` e do `desligar.sh` |
| `COLAB_COMFY_GPU` | `L4` | placa do ⏻ |
| `COLAB_COMFY_GPUS` | `L4,G4` | placas aceitas do Turbo. A tela usa `G4`; para outra, defina `NEXT_PUBLIC_COLAB_TURBO_GPU` no build do web e inclua a placa aqui |
| `COLAB_COMFY_BIND`, `COLAB_COMFY_PORT`, `COLAB_COMFY_PACKS`, `COLAB_COMFY_SESSION` | | repassadas ao `subir.sh` (seção 2) |

### 7.5 Quando algo não funciona

| Na tela | Causa | O que fazer |
|---|---|---|
| Cartão não aparece | não é operador, ou `COMFY_CONTROL_URL`/`COMFY_CONTROL_TOKEN` vazios no engine | conferir o papel do usuário e o `.env`; recriar o engine |
| "controle sem conexão" | controle parado, túnel reverso caído ou token diferente | `curl` do passo 4 na máquina do controle; `wget` do passo 5 dentro do contêiner |
| "ligando…" por muito tempo | instalação ou download em andamento, ou falha no `subir.sh` | `~/.config/comfy-colab/colab.log` |
| "caiu (ligue de novo)" | a sessão existe, mas o túnel do ComfyUI caiu | clicar ⏻: refaz o túnel sem recriar a VM |
| "aberta fora do Reachyn" | há uma sessão aberta pelo navegador, gastando unidades | ⏻ encerra todas; depois ligue pela tela |
| "pronto", mas o modelo falha | o arquivo do modelo ainda não terminou de baixar | `./scripts/comfy-colab/modelos.sh status` |

## 8. Pelo navegador, sem terminal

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

## 9. Cuidados

- O runtime aceita **uma** conexão ssh por vez, e o túnel ocupa essa vaga. Por isso o `modelos.sh` usa `colab exec`. Para outro comando na VM com o túnel aberto: `echo '!nvidia-smi' | colab exec -s comfy`.
- Não rode dois `colab exec` ao mesmo tempo na mesma sessão: o núcleo executa um por vez e o segundo fica preso na fila.
- O `subir.sh` derruba o túnel antigo antes do bootstrap (senão a conexão ssh é recusada) e abre um novo no fim. Se o túnel cair, rode o `subir.sh` de novo: ele reaproveita a sessão e o que já estiver instalado.
- A primeira geração de cada modelo é lenta (carga para a GPU, mais lenta ainda vindo do Drive). As seguintes são rápidas.
- A G4 sai de uma fila dinâmica: em horário de pico o Colab pode recusar a sessão. Nesse caso, suba na L4.
- O `COMFY_URL` aponta para uma única máquina. O cancelamento de gerações (`POST /v1/comfy/interrupt`) interrompe o que estiver rodando nela.
