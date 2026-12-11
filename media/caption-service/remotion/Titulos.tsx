import React from 'react';
import {AbsoluteFill, interpolate, spring, useCurrentFrame, useVideoConfig} from 'remotion';

// TÍTULOS do Motion (2026-12-11): o texto da peça desenhado por CÓDIGO, por cima do clipe animado.
// O modelo de vídeo redesenhava as letras da tela e o texto saía torto ou sumia; aqui ele é
// tipografia de verdade, sempre nítido. A camada sai em WebM transparente e o ffmpeg-service a
// compõe sobre o clipe (mesmo caminho da legenda animada).

export type Titulo = {
  texto: string;
  inicio: number; // s
  fim: number; // s
  papel: 'titulo' | 'apoio'; // título = grande e forte; apoio = menor, logo abaixo
};

export type TitulosProps = {
  itens: Titulo[];
  duration: number;
  fps: number;
  width: number;
  height: number;
  posicao: 'cima' | 'meio' | 'baixo';
  cor: string;
  destaque: string; // cor da barra de marca ao lado do título
  faixa: boolean; // fundo escuro atrás do bloco de texto
};

export const defaultTitulosProps: TitulosProps = {
  itens: [
    {texto: 'Do clique à sua porta', inicio: 0.4, fim: 5.6, papel: 'titulo'},
    {texto: 'em menos de 24 horas', inicio: 1.0, fim: 5.6, papel: 'apoio'},
  ],
  duration: 6,
  fps: 30,
  width: 1080,
  height: 1920,
  posicao: 'baixo',
  cor: '#FFFFFF',
  destaque: '#E8323C',
  faixa: true,
};

const FONTE = "'Liberation Sans', Arial, Helvetica, sans-serif";

const Linha: React.FC<{item: Titulo; base: number; cor: string; destaque: string; faixa: boolean}> = ({item, base, cor, destaque, faixa}) => {
  const frame = useCurrentFrame();
  const {fps} = useVideoConfig();
  const t = frame / fps;
  if (t < item.inicio - 0.05 || t > item.fim + 0.05) {
    return null;
  }
  const entrada = spring({frame: frame - Math.round(item.inicio * fps), fps, config: {damping: 18, stiffness: 140}});
  const saida = interpolate(t, [item.fim - 0.35, item.fim], [1, 0], {extrapolateLeft: 'clamp', extrapolateRight: 'clamp'});
  const titulo = item.papel === 'titulo';
  const tam = Math.round(base * (titulo ? 1 : 0.52));
  return (
    <div
      style={{
        display: 'flex',
        alignItems: 'stretch',
        opacity: Math.min(entrada, saida),
        transform: `translateY(${(1 - entrada) * tam * 0.6}px)`,
        marginTop: titulo ? 0 : Math.round(base * 0.22),
      }}
    >
      {titulo ? <div style={{width: Math.max(6, Math.round(base * 0.09)), backgroundColor: destaque, borderRadius: 4, marginRight: Math.round(base * 0.28)}} /> : null}
      <div
        style={{
          fontFamily: FONTE,
          fontWeight: titulo ? 800 : 500,
          fontSize: tam,
          lineHeight: 1.08,
          letterSpacing: titulo ? -1 : 0,
          color: cor,
          textShadow: faixa ? 'none' : `0 ${Math.round(tam * 0.04)}px ${Math.round(tam * 0.18)}px rgba(0,0,0,0.65)`,
          marginLeft: titulo ? 0 : Math.max(6, Math.round(base * 0.09)) + Math.round(base * 0.28),
        }}
      >
        {item.texto}
      </div>
    </div>
  );
};

export const Titulos: React.FC<TitulosProps> = ({itens, width, height, posicao, cor, destaque, faixa}) => {
  // Base: o título ocupa ~10% da menor dimensão (≈ 108 px num 1080×1920; 7% ficava pequeno no
  // celular). Margens fora da zona da interface dos apps (topo 12%, base 18% no vertical).
  const menor = Math.min(width, height);
  const base = Math.round(menor * 0.1);
  const vertical = height / width > 1.4;
  const margemTopo = Math.round(height * (vertical ? 0.12 : 0.08));
  const margemBase = Math.round(height * (vertical ? 0.18 : 0.1));
  const lateral = Math.round(width * 0.07);
  const alinhar = posicao === 'cima' ? 'flex-start' : posicao === 'meio' ? 'center' : 'flex-end';
  const frame = useCurrentFrame();
  const {fps} = useVideoConfig();
  const t = frame / fps;
  const visivel = itens.some((i) => t >= i.inicio - 0.05 && t <= i.fim + 0.05);
  return (
    <AbsoluteFill style={{justifyContent: alinhar, paddingTop: margemTopo, paddingBottom: margemBase, paddingLeft: lateral, paddingRight: lateral}}>
      <div
        style={{
          display: 'flex',
          flexDirection: 'column',
          alignSelf: 'flex-start',
          maxWidth: width - lateral * 2,
          padding: faixa ? Math.round(base * 0.4) : 0,
          borderRadius: faixa ? Math.round(base * 0.25) : 0,
          backgroundColor: faixa && visivel ? 'rgba(10,10,12,0.62)' : 'transparent',
        }}
      >
        {itens.map((item, i) => (
          <Linha key={i} item={item} base={base} cor={cor} destaque={destaque} faixa={faixa} />
        ))}
      </div>
    </AbsoluteFill>
  );
};
