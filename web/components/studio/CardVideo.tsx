"use client";
import { VolumeDaTrilha } from "@/components/VolumeDaTrilha";
import { usePremiumDisponivel } from "@/lib/premium";

// 🎬 Card de VÍDEO do Estúdio: painel unificado com opções combináveis (ponto de partida, modelo,
// formato e duração, visual, prompt, som e legenda). Saiu do Studio.tsx em 2026-12-10; o estilo
// da legenda agora é a peça única EstiloLegenda (antes era uma cópia dela aqui dentro).

import { AudioLines, Brush, Captions, Clapperboard, Clock, Cpu, Film, Gem, ImagePlus, Languages, Layers, Mic, Music, Palette, PenLine, Ratio, Shapes, Sparkles, Star, UserRound } from "lucide-react";
import { Modelo } from "@/components/Modelo";
import { NarradorSeletor } from "@/components/NarradorSeletor";
import { ComfyStatus, type ComfyInfo } from "@/components/ComfyStatus";
import { EstiloLegenda } from "@/components/EstiloLegenda";
import { Campo, Etapa, GRADE, ICONE_CARD, RODAPE, SEL, SEL_SM, INP } from "@/components/ui/Etapas";
import { ajudaMotor, nomeModelo, rotuloModelo } from "@/lib/motor";
import { gruposDeModelo } from "@/lib/gruposModelo";
import { GRADE_OPTIONS } from "@/lib/effects";
import { emOrdem } from "@/lib/ordem";
import { AutoTextarea } from "./AutoTextarea";
import { CategoriaSelect, EstiloSelect } from "./SeletoresEstilo";
import { CARD as card, DURATIONS, LANGS, VIDEO_STYLES, VID_ASPECTS, maxScenesFor, type Personagem, type SecaoMidia } from "./tipos";
import type { ModelosDeMidia } from "./useModelosDeMidia";
import type { EstilosDeMidia } from "./useEstilosDeMidia";
import type { Referencias } from "./useReferencias";
import type { FormVideo } from "./useFormularios";
import type { OpcoesGerarMidia } from "./gerarMidia";

export function CardVideo(props: {
  secao?: SecaoMidia;
  modelos: ModelosDeMidia;
  estilos: EstilosDeMidia;
  refs: Referencias;
  vid: FormVideo;
  grade: string;
  setGrade: (v: string) => void;
  personagens: Personagem[];
  genChar: string;
  setGenChar: (v: string) => void;
  comfy: ComfyInfo | null;
  busy: string | null;
  anyBusy: boolean;
  draftId: string | null;
  /** Há resumo da pesquisa para o "Gerar prompt de vídeo" partir dele. */
  temResumo: boolean;
  /** Voz clonada do cliente (aparece como opção extra no narrador). */
  myVoice: string | null;
  clonarVoz: (file: File) => void;
  uploadInput: (file: File) => void;
  onCarregarPrompt: () => void;
  salvarPrompt: (content: string, defaultName: string) => void;
  gerarPrompt: () => void;
  gerarMidia: (kind: "video", opts?: OpcoesGerarMidia) => void;
}) {
  // O Premium só aparece quando o modelo está ativo no catálogo (web/lib/premium.ts).
  const PREMIUM_DISPONIVEL = usePremiumDisponivel();
  const { secao, grade, setGrade, personagens, genChar, setGenChar, comfy, busy, anyBusy, draftId, temResumo, myVoice, clonarVoz, uploadInput, salvarPrompt } = props;
  const { videoModels, videoModel, setVideoModel, videoQuality, setVideoQuality } = props.modelos;
  const { vidEstiloSel, escolherEstiloVid, vidPersonaText, setVidPersonaText, gruposVid, categoriaVid, escolherCatVid } = props.estilos;
  const { inputImageUrl, setPickerOpen, limparInput } = props.refs;
  const {
    videoPrompt, setVideoPrompt, vidStyle, setVidStyle, grain, setGrain, duration, setDuration, scenes, setScenes, vidAspect, setVidAspect,
    voice, setVoice, lang, setLang, narration, setNarration, subtitles, setSubtitles, legenda, ajustarLegenda,
    subtitleAnim, setSubtitleAnim, subtitleAccentColor, setSubtitleAccentColor, music, setMusic, premium, setPremium, veoNarration, setVeoNarration,
  } = props.vid;
  const inp = INP;
  // Premium (Veo) = 1 cena com áudio nativo: incompatível com cenas>1, narração e legenda.
  const maxScenes = maxScenesFor(duration); // teto por 5 min: 60 (clipe 5s) ou 30 (clipe 10s)
  // Clipe rápido (aba Vídeo) é UM clipe: filme com várias cenas é a aba Filme (gerador
  // único com quadro aprovado). Dois caminhos para a mesma peça foi o que se eliminou.
  const umClipe = premium || secao === "video";
  const effScenes = umClipe ? 1 : Math.max(1, Math.min(maxScenes, scenes || 1));
  const totalSec = effScenes * Number(duration);
  // v2: modelo/qualidade selecionados → preço ao vivo (p5/p10 × cenas).
  const selVideoModel = videoModels.find((m) => m.slug === videoModel);
  const selQuality = selVideoModel?.qualities?.find((q) => q.key === videoQuality);
  const perClip = selQuality ? (duration === "10" ? selQuality.p10 : selQuality.p5) : (selVideoModel?.cost_credits ?? null);
  const videoCost = !premium && perClip != null ? perClip * effScenes : null;
  const sel = SEL;
  // Voz + idioma — narração no modo Padrão OU "minha narração" no Veo (mesma peça nos dois modos).
  const narrador = (
    <NarradorSeletor lang={lang} value={voice} onChange={setVoice} texto={videoPrompt}
      extra={myVoice ? { id: myVoice, name: "Minha voz (clonada)" } : undefined}
      antes={
        <Campo icone={Languages} rotulo="Idioma">
          <select value={lang} onChange={(e) => setLang(e.target.value)} style={SEL} title="Idioma da narração. Em inglês, o narrador passa a ser uma voz de inglês.">
          {LANGS.map(([v, label]) => <option key={v} value={v}>🗣️ {label}</option>)}
          </select>
        </Campo>
      }
      acoes={<label className="btn edit sm" title="Clonar sua voz a partir de uma amostra de áudio">{busy === "voice" ? "Clonando..." : (myVoice ? "↻ Reclonar voz" : "🎙️ Clonar minha voz")}<input type="file" accept="audio/*" style={{ display: "none" }} onChange={(e) => e.target.files?.[0] && clonarVoz(e.target.files[0])} /></label>} />
  );
  return (
    <div style={{ ...card, borderColor: "rgba(124,58,237,.4)", display: "flex", flexDirection: "column", gap: 18 }}>
      <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
        <span style={{ ...ICONE_CARD, background: "rgba(124,58,237,.18)", color: "#a78bfa" }}><Clapperboard size={18} /></span>
        <strong style={{ fontSize: "1.02rem" }}>Vídeo</strong>
        <span style={{ marginLeft: "auto", display: "flex", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
          {videoModels.some((m) => m.runs_on === "estudio") && <ComfyStatus info={comfy} />}
        </span>
      </div>

      <Etapa n={1} icone={ImagePlus} titulo="Ponto de partida" ajuda="Só texto, ou uma foto que vira o primeiro quadro">
      {/* 🖼️ Partir de uma imagem (i2v) — os controles ficam AQUI DENTRO, e não só no
          card azul acima, porque quem quer "vídeo a partir de foto" olha este painel e
          não encontrava o botão: ele morava num card separado, e o "+ Upload imagem"
          do painel de Imagem (que só joga na galeria) parecia ser o caminho. */}
      <div style={{ display: "flex", gap: 10, alignItems: "center", flexWrap: "wrap", padding: "10px 12px", borderRadius: 10, border: "1px dashed var(--line)" }}>
        {inputImageUrl ? (
          <>
            <img src={inputImageUrl} alt="base do vídeo" style={{ width: 52, height: 52, objectFit: "cover", borderRadius: 8, border: "1px solid var(--line)", display: "block" }} />
            <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", flex: "1 1 180px", minWidth: 0 }}>
              🖼️ Gerando <strong>a partir desta imagem</strong> (i2v) — o vídeo começa nela.
            </span>
            <button type="button" className="btn edit sm" onClick={limparInput}>✕ Usar só texto</button>
          </>
        ) : (
          <>
            <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", flex: "1 1 180px", minWidth: 0 }}>
              🖼️ Quer o vídeo <strong>a partir de uma foto</strong>? Escolha a imagem inicial:
            </span>
            <label className="btn edit sm">
              {busy === "up-input" ? "Enviando…" : "⬆️ Enviar foto"}
              <input type="file" accept="image/*" style={{ display: "none" }} disabled={anyBusy} onChange={(e) => e.target.files?.[0] && uploadInput(e.target.files[0])} />
            </label>
            <button type="button" className="btn edit sm" onClick={() => setPickerOpen(true)}>🖼️ Da galeria</button>
          </>
        )}
      </div>
      </Etapa>

      <Etapa n={2} icone={Cpu} titulo="Modelo e qualidade">
        <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
          <button type="button" onClick={() => setPremium(false)} className={!premium ? "chip on" : "chip"}><Layers size={14} /> Escolher modelo</button>
          {/* "Premium com áudio nativo" escondido em 2026-12-10: o modelo que o engine chama foi retirado pelo provedor (404 em toda tentativa). Volta com PREMIUM_DISPONIVEL quando o engine apontar para o modelo novo. */}
          {PREMIUM_DISPONIVEL && <button type="button" onClick={() => setPremium(true)} className={premium ? "chip on" : "chip"} title="Qualidade Premium (Veo): 1 cena com áudio nativo"><Star size={14} /> Premium com áudio nativo</button>}
        </div>
        {!premium && (
          <div style={GRADE}>
            {videoModels.length > 1 && (
              <Campo icone={Layers} rotulo="Modelo" largo>
                <select value={videoModel} onChange={(e) => setVideoModel(e.target.value)} style={sel} title="Modelo de IA do vídeo — cada um tem qualidade e custo diferentes">
                  {/* Separados por onde rodam, igual ao card de Imagem e ao Personagem (lib/gruposModelo.ts). */}
                  {gruposDeModelo(videoModels, nomeModelo).map(([grupo, itens]) => (
                    <optgroup key={grupo} label={grupo}>
                      {itens.map((m) => <option key={m.slug} value={m.slug}>{rotuloModelo(m)}{!m.qualities?.length && m.cost_credits != null ? ` · ${m.cost_credits} créd` : ""}</option>)}
                    </optgroup>
                  ))}
                </select>
              </Campo>
            )}
        {!premium && selVideoModel?.qualities && selVideoModel.qualities.length > 1 && (
          <Campo icone={Gem} rotulo="Qualidade">
            <select value={videoQuality} onChange={(e) => setVideoQuality(e.target.value)} style={sel} title="Resolução — mais alta = melhor qualidade e mais créditos">
              {selVideoModel.qualities.map((q) => {
                const p = duration === "10" ? q.p10 : q.p5;
                return <option key={q.key} value={q.key}>{q.label}{p != null ? ` · ${p} créd` : ""}</option>;
              })}
            </select>
          </Campo>
        )}
          </div>
        )}
      {/* Premium (Veo): opção de trocar o áudio nativo pela narração própria */}
      {premium && (
        <div style={{ display: "flex", gap: 8, alignItems: "center", flexWrap: "wrap" }}>
          <button type="button" onClick={() => setVeoNarration((v) => !v)} className={veoNarration ? "chip on" : "chip"} title="Gera o Veo SEM o áudio nativo e coloca a SUA narração (voz) por cima, com legenda">🎙️ Minha narração{veoNarration ? " ✓" : ""}</button>
          <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem" }}>{veoNarration ? "Veo mudo + sua voz + legenda (a IA escreve um roteiro curto da referência)." : "Padrão: 1 cena com o áudio nativo do Veo."}</span>
        </div>
      )}
      </Etapa>

      <Etapa n={3} icone={Film} titulo="Formato e duração">
        <div style={GRADE}>
          <Campo icone={Ratio} rotulo="Formato">
            <select value={vidAspect} onChange={(e) => setVidAspect(e.target.value)} disabled={premium} style={{ ...sel, opacity: premium ? 0.55 : 1 }} title="Vertical (9:16) ou horizontal (16:9)">
              {VID_ASPECTS.map(([v, label]) => <option key={v} value={v}>{label}</option>)}
            </select>
          </Campo>
          {secao !== "video" && (
            <Campo icone={Layers} rotulo={`Cenas (1–${maxScenes})`}>
              <input type="number" min={1} max={maxScenes} value={effScenes} disabled={premium}
                onChange={(e) => setScenes(Math.max(1, Math.min(maxScenes, Number(e.target.value) || 1)))}
                style={{ ...sel, backgroundImage: "none", opacity: premium ? 0.55 : 1 }} title={`Quantas cenas/clipes o vídeo terá (1 = curto; até ${maxScenes} para ~5 min). Cada cena gasta uma geração.`} />
            </Campo>
          )}
          <Campo icone={Clock} rotulo="Duração de cada clipe">
            <select value={duration} onChange={(e) => setDuration(e.target.value)} style={sel} title="Duração (em segundos) de cada cena/clipe">
              {DURATIONS.map(([v, label]) => <option key={v} value={v}>{label}</option>)}
            </select>
          </Campo>
        </div>
      <p className="txt" style={{ color: "var(--muted)", fontSize: ".75rem", margin: "-4px 0 0" }}>
        ⏳ Duração total ≈ <strong style={{ color: "var(--peach)" }}>{totalSec >= 60 ? `${Math.floor(totalSec / 60)}min${totalSec % 60 ? ` ${totalSec % 60}s` : ""}` : `${totalSec}s`}</strong> ({effScenes} {effScenes === 1 ? "cena" : "cenas"} × {duration}s · máx 5 min){narration && !premium ? " · com narração, cada cena se ajusta à fala (pode variar)" : ""}
        {videoCost != null && <span style={{ color: "var(--green)" }}> · 💎 {videoCost} créd{effScenes > 1 && perClip != null ? ` (${perClip}×${effScenes})` : ""}</span>}
        {effScenes >= 6 && <span style={{ color: "#f59e0b" }}> · ⚠️ {effScenes} cenas = {effScenes} gerações de IA (mais tempo e custo)</span>}
      </p>
      </Etapa>

      <Etapa n={4} icone={Palette} titulo="Visual" ajuda={premium ? "No Premium só a técnica vale" : "Como é filmado, a direção e a cor"}>
        <div style={GRADE}>
          <Campo icone={Brush} rotulo="Técnica">
            <select value={vidStyle} onChange={(e) => setVidStyle(e.target.value)} style={sel} title="Como o vídeo é filmado: cinematográfico, dinâmico, anime, 3D…">
              {emOrdem(VIDEO_STYLES, ([, label]) => label).map(([v, label]) => <option key={v} value={v}>{label}</option>)}
            </select>
          </Campo>
          {!premium && gruposVid.length > 0 && (
            <Campo icone={Shapes} rotulo="Categoria">
              <CategoriaSelect value={categoriaVid} onChange={escolherCatVid} grupos={gruposVid} style={sel} />
            </Campo>
          )}
          {!premium && (
            <Campo icone={Sparkles} rotulo="Estilo">
              <EstiloSelect
                value={vidEstiloSel} onChange={escolherEstiloVid} grupos={gruposVid} categoria={categoriaVid} style={sel} semNenhum
                vazio="Automático (cinematográfico)"
                title="Movimento de câmera, ritmo e look, dentro da categoria escolhida ('Formato' define a estrutura: gancho, produto 360°…). Crie os seus na aba Prompts."
              />
            </Campo>
          )}
          {!premium && (
            <Campo icone={Palette} rotulo="Cor">
              <select value={grade} onChange={(e) => setGrade(e.target.value)} style={sel} title="Acabamento visual da montagem (color grade)">
                {GRADE_OPTIONS.map(([v, label]) => <option key={v} value={v}>{label}</option>)}
              </select>
            </Campo>
          )}
          {personagens.length > 0 && (
            <Campo icone={UserRound} rotulo="Personagem">
              <select value={genChar} onChange={(e) => setGenChar(e.target.value)} style={sel} title="Trava a identidade do personagem no clipe (o servidor injeta o lock no prompt). É o mesmo personagem escolhido no card de Imagem.">
                <option value="">Nenhum</option>
                {personagens.map((c) => <option key={c.id} value={String(c.id)}>{c.name}</option>)}
              </select>
            </Campo>
          )}
        </div>
        {!premium && (
          <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
            <button type="button" onClick={() => setGrain((v) => !v)} className={grain ? "chip on" : "chip"} title="Ruído de filme sutil (grain), junto do color grade"><Film size={14} /> Grão de filme{grain ? " ✓" : ""}</button>
          </div>
        )}
      {vidEstiloSel === "custom" && !premium && (
        <textarea
          className="txt"
          value={vidPersonaText}
          onChange={(e) => setVidPersonaText(e.target.value)}
          rows={3}
          placeholder="Ex.: Câmera na mão com micro-tremor, dolly lento de aproximação, corte no beat, grade teal and orange."
          style={{ width: "100%", resize: "vertical" }}
        />
      )}
      </Etapa>

      <Etapa n={5} icone={PenLine} titulo="Prompt">
      {/* Prompt do vídeo (opcional) — gerado SÓ sob demanda, já no formato/duração escolhidos */}
      <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
        <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
          <label className="txt" style={{ color: "var(--muted)", fontSize: ".82rem" }}>Prompt do vídeo (opcional)</label>
          <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
            <button className="btn edit sm" onClick={props.onCarregarPrompt} title="Carregar da aba Prompts">📂</button>
            <button className="btn edit sm" onClick={() => salvarPrompt(videoPrompt, "Prompt de vídeo")} title="Salvar na aba Prompts">💾</button>
            {draftId && temResumo && <Modelo kind="text" title="Modelo de IA que escreve o prompt" />}
            {draftId && temResumo && (
              <button className="btn edit sm" disabled={anyBusy} onClick={props.gerarPrompt} title="Gera um prompt de vídeo a partir da referência, já no formato/duração escolhidos — cada clique varia">{busy === "vidprompt" ? "Gerando…" : "🎲 Gerar prompt de vídeo"}</button>
            )}
          </div>
        </div>
        <AutoTextarea value={videoPrompt} onChange={setVideoPrompt} minHeight={70} style={{ ...inp, lineHeight: 1.5, fontFamily: "inherit" }} placeholder="ex: a empresária caminhando pela loja, câmera acompanhando, luz natural, ritmo dinâmico" />
      </div>
      </Etapa>

      {!premium && (
        <Etapa n={6} icone={AudioLines} titulo="Som e legenda" ajuda="Cada opção ligada aumenta tempo e custo">
          <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
            <button type="button" onClick={() => setNarration((v) => !v)} className={narration ? "chip on" : "chip"} title="Adiciona voz narrando o conteúdo"><Mic size={14} /> Narração{narration ? " ✓" : ""}</button>
            <button type="button" onClick={() => setSubtitles((v) => !v)} className={subtitles ? "chip on" : "chip"} title="Legenda na tela (permitida mesmo sem narração)"><Captions size={14} /> Legenda{subtitles ? " ✓" : ""}</button>
            <button type="button" onClick={() => setMusic((v) => !v)} className={music ? "chip on" : "chip"} title="Trilha musical de fundo"><Music size={14} /> Música{music ? " ✓" : ""}</button>
            {music && <VolumeDaTrilha />}
          </div>
          {/* Voz + idioma — narração no modo Padrão OU "minha narração" no Veo */}
          {((narration && !premium) || (premium && veoNarration)) && narrador}
          {/* Estilo da legenda — só no modo Padrão com Legenda ligada. O vídeo já sai com a legenda
              no visual escolhido; o ajuste fino fica pro pós-processamento. Espelha o Histórias. */}
          {subtitles && !premium && (
            <EstiloLegenda estilo={legenda} onChange={ajustarLegenda} aspect={vidAspect}>
              {/* 🎞️ ANIMAÇÃO DA LEGENDA — estava IMPLEMENTADA de ponta a ponta e inalcançável:
                  o engine aceita subtitleAnim/subtitleAccentColor em /v1/video, o Studio já
                  mandava os dois (ver gerarMidia), mas `setSubtitleAnim` nunca era chamado —
                  não existia controle nenhum, então o preset ficava "" pra sempre e a legenda
                  saía sempre queimada. Faltava só isto aqui. */}
              <div className="leg-grade">
                <label className="leg-campo" title="Queimada: o texto entra fixo no vídeo. Os presets animam a legenda palavra a palavra (estilo Reels/TikTok), realçando a que está sendo falada.">
                  <span style={{ color: "var(--muted)" }}>Animação</span>
                  <select value={subtitleAnim} onChange={(e) => setSubtitleAnim(e.target.value)} style={SEL_SM}>
                    <option value="">Queimada (fixa)</option>
                    <option value="pop">Pop</option>
                    <option value="karaoke">Karaokê</option>
                    <option value="bounce">Bounce</option>
                  </select>
                </label>
                {/* A cor de realce só existe no modo animado (é a palavra ATIVA) — fora dele
                    seria um controle sem efeito, que é o bug que acabamos de corrigir. */}
                {subtitleAnim && (
                  <label className="leg-campo" title="Cor da palavra que está sendo falada naquele instante">
                    <span style={{ color: "var(--muted)" }}>Realce</span>
                    <input type="color" value={subtitleAccentColor} onChange={(e) => setSubtitleAccentColor(e.target.value)} />
                  </label>
                )}
              </div>
            </EstiloLegenda>
          )}
          {subtitles && !narration && <p className="txt" style={{ color: "var(--muted)", fontSize: ".74rem", margin: 0 }}>Sem narração, a legenda usa um tempo estimado por cena.</p>}
        </Etapa>
      )}
      {premium && ((narration && !premium) || (premium && veoNarration)) && narrador}

      <div style={RODAPE}>
        <button
          className="btn ok auto"
          disabled={anyBusy}
          onClick={() => props.gerarMidia("video", {
            imageUrl: inputImageUrl || undefined,
            video: {
              scenes: effScenes, duration,
              narration: premium ? veoNarration : narration,
              subtitles: premium ? veoNarration : subtitles,
              music, premium,
              voice_id: (premium ? veoNarration : narration) ? voice : undefined,
              lang, style: vidStyle,
            },
          })}
          title="Gera o vídeo com as opções selecionadas"
        >{busy === "video" ? "⏳ Gerando vídeo… (aguarde)" : <><Clapperboard size={15} /> Gerar vídeo</>}</button>
        <span style={{ marginLeft: "auto", display: "flex", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
        {premium
          ? <span className="badge" title="Qualidade Premium: 1 cena com áudio nativo, por uma rota própria — o modelo do seletor não se aplica.">⭐ Premium · áudio nativo</span>
          : selVideoModel && (
            <span className="badge" title={ajudaMotor(selVideoModel)}>
              {rotuloModelo(selVideoModel)}{perClip != null ? ` · ${perClip} créditos/clipe` : ""}
            </span>
          )}
        </span>
      </div>
    </div>
  );
}
