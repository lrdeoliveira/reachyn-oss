"use client";

// 🖼️ Card de IMAGEM do Estúdio: ponto de partida (texto ou imagem com papéis), modelo e tamanho,
// visual, prompt e os botões de imagem, GIF e logo. Saiu do Studio.tsx em 2026-12-10.

import { Brush, Cpu, Film, Gem, Image as ImageIcon, ImagePlus, Layers, Palette, PenLine, Ratio, Shapes, Sparkles, Tag, UserRound, WandSparkles } from "lucide-react";
import { Modelo } from "@/components/Modelo";
import { CameraLenteCampos } from "@/components/CameraLenteCampos";
import { ComfyStatus, type ComfyInfo } from "@/components/ComfyStatus";
import { Campo, Etapa, GRADE, ICONE_CARD, RODAPE, SEL, INP } from "@/components/ui/Etapas";
import type { useDialogo } from "@/components/ui/Dialogo";
import { sfetch } from "@/lib/api";
import { ajudaMotor, nomeModelo, rotuloModelo } from "@/lib/motor";
import { gruposDeModelo } from "@/lib/gruposModelo";
import { IMAGE_STYLES as STYLES } from "@/lib/imageStyles";
import { tituloLimpo } from "@/lib/estilos";
import { GRADE_OPTIONS } from "@/lib/effects";
import { emOrdem } from "@/lib/ordem";
import { AutoTextarea } from "./AutoTextarea";
import { CategoriaSelect, EstiloSelect } from "./SeletoresEstilo";
import { CARD as card, IMG_ASPECTS, LOGO_PRESETS, REF_ROLES, type GerarPeca, type Personagem, type RefRole } from "./tipos";
import type { ModelosDeMidia } from "./useModelosDeMidia";
import type { EstilosDeMidia } from "./useEstilosDeMidia";
import type { Referencias } from "./useReferencias";
import type { FormImagem } from "./useFormularios";
import type { OpcoesGerarMidia } from "./gerarMidia";

export function CardImagem(props: {
  modelos: ModelosDeMidia;
  estilos: EstilosDeMidia;
  refs: Referencias;
  img: FormImagem;
  grade: string;
  setGrade: (v: string) => void;
  personagens: Personagem[];
  genChar: string;
  setGenChar: (v: string) => void;
  comfy: ComfyInfo | null;
  /** Restringe os botões a uma peça só (abas Imagem, GIF e Logo). */
  gerar?: GerarPeca;
  busy: string | null;
  anyBusy: boolean;
  draftId: string | null;
  /** Há resumo da pesquisa para o "Gerar prompt de imagem" partir dele. */
  temResumo: boolean;
  uploadInput: (file: File) => void;
  onCarregarPrompt: () => void;
  salvarPrompt: (content: string, defaultName: string) => void;
  gerarPrompt: () => void;
  gerarMidia: (kind: "image" | "gif" | "logo", opts?: OpcoesGerarMidia) => void;
  setMsg: (m: string | null) => void;
  perguntar: ReturnType<typeof useDialogo>["perguntar"];
}) {
  const { grade, setGrade, personagens, genChar, setGenChar, comfy, gerar, busy, anyBusy, draftId, temResumo, uploadInput, salvarPrompt, setMsg, perguntar } = props;
  const { imageModels, imageModel, setImageModel, imageQuality, setImageQuality, videoModels, gifVideoModel, setGifVideoModel } = props.modelos;
  const { estiloSel, escolherEstiloImg, personaText, setPersonaText, setPersonas, corId, setCorId, personasCor, gruposImg, categoriaImg, escolherCatImg } = props.estilos;
  const { inputImageUrl, refRole, setRefRole, refsExtra, setRefsExtra, setPickerAlvo, setPickerOpen, limparInput } = props.refs;
  const { imagePrompt, setImagePrompt, imgStyle, setImgStyle, camLente, setCamLente, logoPreset, setLogoPreset, imgAspect, setImgAspect } = props.img;
  const mostra = (p: GerarPeca) => !gerar || gerar === p;
  const inp = INP;
  // Ordem do card = ordem de criação (2026-12-10, pedido do Luciano): de onde parte →
  // modelo e tamanho → visual → prompt → gerar. Antes era uma fileira única de selects.
  const sel = SEL;
  return (
    <div style={{ ...card, borderColor: "rgba(14,165,233,.35)", display: "flex", flexDirection: "column", gap: 18 }}>
      <div style={{ display: "flex", alignItems: "center", gap: 10, flexWrap: "wrap" }}>
        <span style={{ ...ICONE_CARD, background: "rgba(14,165,233,.15)", color: "#38bdf8" }}><ImageIcon size={18} /></span>
        <strong style={{ fontSize: "1.02rem" }}>Imagem</strong>
        <span style={{ marginLeft: "auto", display: "flex", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
          {imageModels.some((m) => m.runs_on === "estudio") && <ComfyStatus info={comfy} />}
        </span>
      </div>

      <Etapa n={1} icone={ImagePlus} titulo="Ponto de partida" ajuda="Só texto, ou uma imagem base para transformar">
      <div style={{ display: "flex", gap: 10, alignItems: "center", flexWrap: "wrap", padding: "10px 12px", borderRadius: 10, border: "1px dashed var(--line)" }}>
        {inputImageUrl ? (
          <>
            <span style={{ display: "inline-flex", flexDirection: "column", gap: 4, alignItems: "center" }}>
              <img src={inputImageUrl} alt="referência principal" style={{ width: 52, height: 52, objectFit: "cover", borderRadius: 8, border: "1px solid var(--line)", display: "block" }} />
              <select value={refRole} onChange={(e) => setRefRole(e.target.value as RefRole)} style={{ ...sel, width: "auto", height: 26, padding: "0 22px 0 7px", fontSize: ".68rem", backgroundPosition: "right 6px center" }} title={REF_ROLES.find(([v]) => v === refRole)?.[2]}>
                {REF_ROLES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
              </select>
            </span>
            {/* Refs EXTRAS: cada uma com papel próprio. É o que torna útil mandar mais de
                uma — sem papel, o modelo copia tudo de todas e sai colagem. */}
            {refsExtra.map((rf, i) => (
              <span key={rf.url} style={{ display: "inline-flex", flexDirection: "column", gap: 4, alignItems: "center", position: "relative" }}>
                <img src={rf.url} alt={`referência ${i + 2}`} style={{ width: 52, height: 52, objectFit: "cover", borderRadius: 8, border: "1px solid var(--line)", display: "block" }} />
                <button className="sobre-midia sm" type="button" onClick={() => setRefsExtra((c) => c.filter((x) => x.url !== rf.url))} title="Remover" style={{ position: "absolute", top: -5, right: -5 }}>✕</button>
                <select value={rf.role} onChange={(e) => setRefsExtra((c) => c.map((x) => x.url === rf.url ? { ...x, role: e.target.value as RefRole } : x))} style={{ ...sel, width: "auto", height: 26, padding: "0 22px 0 7px", fontSize: ".68rem", backgroundPosition: "right 6px center" }} title={REF_ROLES.find(([v]) => v === rf.role)?.[2]}>
                  {REF_ROLES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                </select>
              </span>
            ))}
            <span className="txt" style={{ color: "var(--muted)", fontSize: ".76rem", flex: "1 1 160px", minWidth: 0 }}>
              {refsExtra.length === 0
                ? <>🖼️ Gerando <strong>a partir desta imagem</strong>. Some outra para combinar papéis — ex.: identidade de uma, direção de arte de outra.</>
                : <>🖼️ {refsExtra.length + 1} referências, cada uma com seu papel. O prompt abaixo diz o que fazer com elas.</>}
            </span>
            {refsExtra.length < 2 && (
              <span style={{ display: "inline-flex", gap: 4 }}>
                <label className="btn edit sm" title="Somar outra imagem de referência">
                  + ⬆️
                  <input type="file" accept="image/*" style={{ display: "none" }} disabled={anyBusy} onClick={() => setPickerAlvo("extra")} onChange={(e) => e.target.files?.[0] && uploadInput(e.target.files[0])} />
                </label>
                <button type="button" className="btn edit sm" onClick={() => { setPickerAlvo("extra"); setPickerOpen(true); }} title="Somar outra referência da galeria">+ 🖼️</button>
              </span>
            )}
            <button type="button" className="btn edit sm" onClick={limparInput}>✕ Usar só texto</button>
          </>
        ) : (
          <>
            <span className="txt" style={{ color: "var(--muted)", fontSize: ".78rem", flex: "1 1 180px", minWidth: 0 }}>
              🖼️ Quer partir <strong>de uma imagem</strong> em vez de só texto? Escolha a base:
            </span>
            <label className="btn edit sm">
              {busy === "up-input" ? "Enviando…" : "⬆️ Enviar do computador"}
              <input type="file" accept="image/*" style={{ display: "none" }} disabled={anyBusy} onClick={() => setPickerAlvo("principal")} onChange={(e) => e.target.files?.[0] && uploadInput(e.target.files[0])} />
            </label>
            <button type="button" className="btn edit sm" onClick={() => { setPickerAlvo("principal"); setPickerOpen(true); }}>🖼️ Da galeria</button>
          </>
        )}
      </div>
      </Etapa>

      <Etapa n={2} icone={Cpu} titulo="Modelo e tamanho">
        <div style={GRADE}>
          {imageModels.length > 1 && (
            <Campo icone={Layers} rotulo="Modelo" largo>
            <select value={imageModel} onChange={(e) => setImageModel(e.target.value)} disabled={Boolean(inputImageUrl)} style={{ ...sel, opacity: inputImageUrl ? .5 : 1 }} title={inputImageUrl ? "Ao partir de uma imagem, quem gera é o motor especialista em transformação — esta escolha não se aplica." : "Modelo de IA da imagem — cada um tem qualidade e custo diferentes"}>
              {/* ORIGEM na frente ("☁️ KIE · …", "✨ Higgsfield · …", "🎛️ ComfyUI · …",
                  "💻 Mac · …"), igual às abas Imagem/Vídeo: é o que separa de qual conta
                  sai a peça quando vários motores cobram de bolsos diferentes. O cliente
                  recebe só o ícone — `origem` não chega nele (white-label #6). */}
              {/* Separados por onde rodam, como no Personagem (lib/gruposModelo.ts). */}
              {gruposDeModelo(imageModels, nomeModelo).map(([grupo, itens]) => (
                <optgroup key={grupo} label={grupo}>
                  {itens.map((m) => <option key={m.slug} value={m.slug}>{rotuloModelo(m)}{!m.qualities?.length && m.cost_credits != null ? ` · ${m.cost_credits} créd` : ""}</option>)}
                </optgroup>
              ))}
            </select>
            </Campo>
          )}
        {(() => {
          const im = imageModels.find((m) => m.slug === imageModel);
          return im?.qualities && im.qualities.length > 1 ? (
            <Campo icone={Gem} rotulo="Qualidade">
              <select value={imageQuality} onChange={(e) => setImageQuality(e.target.value)} disabled={Boolean(inputImageUrl)} style={{ ...sel, opacity: inputImageUrl ? .5 : 1 }} title={inputImageUrl ? "Ao partir de uma imagem, a resolução segue a imagem de base — esta escolha não se aplica." : "Resolução — mais alta = melhor qualidade e mais créditos"}>
                {im.qualities.map((q) => <option key={q.key} value={q.key}>{q.label}{q.p != null ? ` · ${q.p} créd` : ""}</option>)}
              </select>
            </Campo>
          ) : null;
        })()}
          {gerar === "gif" && videoModels.length > 0 && (
            <Campo icone={Film} rotulo="Motor da animação" largo>
              <select value={gifVideoModel} onChange={(e) => setGifVideoModel(e.target.value)} style={sel}
                title="Quem anima o quadro. O GIF primeiro gera a imagem com o modelo acima (ou usa a sua imagem) e depois dá movimento a ela.">
                <option value="">Padrão (Grok)</option>
                {gruposDeModelo(videoModels, nomeModelo).map(([grupo, itens]) => (
                  <optgroup key={grupo} label={grupo}>
                    {itens.map((m) => <option key={m.slug} value={m.slug}>{rotuloModelo(m)}</option>)}
                  </optgroup>
                ))}
              </select>
            </Campo>
          )}
          <Campo icone={Ratio} rotulo="Formato">
            <select value={imgAspect} onChange={(e) => setImgAspect(e.target.value)} style={sel} title="Tamanho/proporção da imagem">
              {IMG_ASPECTS.map(([v, label]) => <option key={v} value={v}>{label}</option>)}
            </select>
          </Campo>
        </div>
      </Etapa>

      <Etapa n={3} icone={Palette} titulo="Visual" ajuda="Do que a imagem é feita, a direção e a cor">
        <div style={GRADE}>
          <Campo icone={Brush} rotulo="Técnica">
            <select value={imgStyle} onChange={(e) => setImgStyle(e.target.value)} style={sel} title="Do que a imagem é feita: foto, 3D, anime, aquarela…">
              {emOrdem(STYLES, ([, label]) => label).map(([v, label]) => <option key={v} value={v}>{label}</option>)}
            </select>
          </Campo>
          {gruposImg.length > 0 && (
            <Campo icone={Shapes} rotulo="Categoria">
              <CategoriaSelect value={categoriaImg} onChange={escolherCatImg} grupos={gruposImg} style={sel} />
            </Campo>
          )}
          <Campo icone={Sparkles} rotulo="Estilo">
            <EstiloSelect
              value={estiloSel} onChange={escolherEstiloImg} grupos={gruposImg} categoria={categoriaImg} style={sel}
              vazio="Automático (direção de fotografia em fotos)"
              title="A direção de lente, luz e textura, dentro da categoria escolhida. Automático: em fotos, aplica o Diretor de Fotografia. Crie os seus na aba Prompts."
            />
          </Campo>
          <Campo icone={Palette} rotulo="Cor">
          <select
            value={corId && personasCor.some((p) => String(p.id) === corId) ? `persona:${corId}` : `grade:${grade}`}
            onChange={(e) => {
              const [tipo, val] = e.target.value.split(":");
              if (tipo === "persona") { setCorId(val); setGrade("natural"); }
              else { setGrade(val); setCorId(""); }
            }}
            style={sel}
            title="A cor da imagem. O filtro é exato e entra depois de gerar; a direção de cor é interpretada pelo modelo durante a geração. Nenhum dos dois cobra crédito à parte."
          >
            <optgroup label="Filtro — exato, aplicado depois">
              {GRADE_OPTIONS.map(([v, label]) => <option key={v} value={`grade:${v}`}>{label}</option>)}
            </optgroup>
            {personasCor.length > 0 && (
              <optgroup label="Direção de cor — interpretada na geração">
                {personasCor.map((p) => <option key={p.id} value={`persona:${p.id}`}>{tituloLimpo(p.title)}</option>)}
              </optgroup>
            )}
          </select>
          </Campo>
        {personagens.length > 0 && (
          <Campo icone={UserRound} rotulo="Personagem">
            <select value={genChar} onChange={(e) => setGenChar(e.target.value)} style={sel} title="Trava a identidade do personagem na geração (o servidor injeta o lock no prompt). Vale para a imagem e para o vídeo.">
              <option value="">Nenhum</option>
              {personagens.map((c) => <option key={c.id} value={String(c.id)}>{c.name}</option>)}
            </select>
          </Campo>
        )}
        </div>
      {estiloSel === "custom" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
          <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
            <label className="txt" style={{ color: "var(--muted)", fontSize: ".82rem" }}>Seu estilo (só desta geração)</label>
            <button
              className="btn edit sm"
              title="Salvar na aba Prompts pra reusar depois"
              onClick={async () => {
                const txt = personaText.trim();
                if (!txt) return setMsg("❌ Escreva a persona antes de salvar.");
                const rr = await perguntar({ titulo: "Salvar estilo na aba Prompts", confirmar: "Salvar", campos: [{ label: "Nome", placeholder: "🎨 Estilo: minha" }] });
                const title = (rr?.[0] ?? "").trim();
                if (!title) return;
                const r = await sfetch("/api/prompts", {
                  method: "POST", headers: { "Content-Type": "application/json" },
                  body: JSON.stringify({ title, kind: "image", content: txt }),
                });
                const d = await r.json();
                if (!d.ok) return setMsg("❌ Não deu pra salvar a persona.");
                setPersonas((cur) => [{ id: d.prompt.id, title: d.prompt.title }, ...cur]);
                escolherEstiloImg(`p:${d.prompt.id}`); // passa a usar a salva
                setMsg("✅ Persona salva na aba Prompts.");
              }}
           >💾</button>
          </div>
          <textarea
            className="txt"
            value={personaText}
            onChange={(e) => setPersonaText(e.target.value)}
            rows={3}
            placeholder="Ex.: Componha como still de cinema — lente anamórfica, luz lateral dura, grade teal and orange, grão de filme 35mm."
            style={{ width: "100%", resize: "vertical" }}
          />
        </div>
      )}
      <div style={{ display: "flex", flexDirection: "column", gap: 8, marginTop: 4 }}>
        <span className="txt" style={{ color: "var(--muted)", fontSize: ".74rem", textTransform: "uppercase", letterSpacing: ".04em" }}>Câmera e lente</span>
        <CameraLenteCampos valor={camLente} onChange={setCamLente} />
      </div>
      </Etapa>

      <Etapa n={4} icone={PenLine} titulo="Prompt">
      {/* Prompt opcional — gerado SÓ sob demanda, já condizente com o formato escolhido */}
      <div style={{ display: "flex", flexDirection: "column", gap: 6 }}>
        <div style={{ display: "flex", justifyContent: "space-between", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
          <label className="txt" style={{ color: "var(--muted)", fontSize: ".82rem" }}>{inputImageUrl ? "O que mudar nesta imagem" : "Prompt da imagem (opcional)"}</label>
          <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
            <button className="btn edit sm" onClick={props.onCarregarPrompt} title="Carregar da aba Prompts">📂</button>
            <button className="btn edit sm" onClick={() => salvarPrompt(imagePrompt, "Prompt de imagem")} title="Salvar na aba Prompts">💾</button>
            {draftId && temResumo && <Modelo kind="text" title="Modelo de IA que escreve o prompt" />}
            {draftId && temResumo && (
              <button className="btn edit sm" disabled={anyBusy} onClick={props.gerarPrompt} title="Gera um prompt de imagem a partir da referência, já no formato escolhido — cada clique varia">{busy === "imgprompt" ? "Gerando…" : "🎲 Gerar prompt de imagem"}</button>
            )}
          </div>
        </div>
        <AutoTextarea value={imagePrompt} onChange={setImagePrompt} minHeight={70} style={{ ...inp, lineHeight: 1.5, fontFamily: "inherit" }} placeholder={inputImageUrl ? "ex: troque o fundo por uma loja iluminada e deixe a luz mais quente, mantendo a pessoa igual" : "ex: uma pequena empresária sorrindo no balcão da loja com um tablet mostrando gráficos de crescimento"} />
      </div>
      </Etapa>

      <div style={RODAPE}>
        {mostra("image") && (
        <button className="btn ok auto" disabled={anyBusy} onClick={() => props.gerarMidia("image", { imageUrl: inputImageUrl || undefined })} title={inputImageUrl ? "Transforma a imagem escolhida seguindo o prompt" : "Gera uma imagem nova a partir do prompt"}>{busy === "image" ? (inputImageUrl ? "Transformando..." : "Gerando...") : (inputImageUrl ? <><WandSparkles size={15} /> Transformar imagem</> : <><ImageIcon size={15} /> Gerar imagem</>)}</button>)}
        {mostra("gif") && (
        <button className="btn ok auto" disabled={anyBusy} onClick={() => props.gerarMidia("gif", { imageUrl: inputImageUrl || undefined })} title={inputImageUrl ? "Anima a imagem escolhida num GIF (loop curto)" : "Gera primeiro a imagem com o modelo escolhido e depois a anima num GIF (loop curto)"}>{busy === "gif" ? "Gerando GIF…" : <><Sparkles size={15} /> {inputImageUrl ? "Animar em GIF" : "Gerar GIF"}</>}</button>)}
        {/* Logo = botão + o preset dele, lado a lado. Juntos porque o preset só existe
            em função deste botão; separados, viravam uma opção órfã lá em cima. */}
        {mostra("logo") && (
        <span style={{ display: "inline-flex", alignItems: "center", gap: 6 }}>
          <button className="btn ok auto" disabled={anyBusy} onClick={() => props.gerarMidia("logo")} title="Gera um logotipo com o preset ao lado — sempre a partir do texto, ignora a imagem de base">{busy === "logo" ? "Gerando…" : <><Tag size={15} /> Gerar logo</>}</button>
          <select value={logoPreset} onChange={(e) => setLogoPreset(e.target.value)} style={{ ...sel, width: "auto", maxWidth: "100%", height: 38, fontSize: ".78rem" }} title="Estilo do logotipo — vale só para o botão ao lado" aria-label="Preset do logo">
            {LOGO_PRESETS.map(([v, label]) => <option key={v} value={v}>{label}</option>)}
          </select>
        </span>)}
        {(() => {
          const cur = imageModels.find((m) => m.slug === imageModel);
          if (!cur) return null;
          // i2i não usa o modelo do seletor (quem transforma é o motor especialista),
          // então anunciar o motor escolhido aqui seria mentira.
          if (inputImageUrl) return <span className="badge" style={{ marginLeft: "auto" }} title="Ao partir de uma imagem, quem gera é o motor especialista em transformação — o modelo do seletor não se aplica.">🖼️ i2i · motor de transformação</span>;
          const q = cur.qualities?.find((x) => x.key === imageQuality);
          const custo = q?.p ?? cur.cost_credits;
          return (
            <span className="badge" style={{ marginLeft: "auto" }} title={ajudaMotor(cur)}>
              {rotuloModelo(cur)}{custo != null ? ` · ${custo} créditos` : ""}
            </span>
          );
        })()}
      </div>
    </div>
  );
}
