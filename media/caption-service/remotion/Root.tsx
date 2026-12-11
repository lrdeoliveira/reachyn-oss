import React from 'react';
import {Composition} from 'remotion';
import {Captions, type CaptionsProps, defaultCaptionsProps} from './Captions';
import {Titulos, type TitulosProps, defaultTitulosProps} from './Titulos';

// Composição única "captions". Dimensões/fps/duração vêm dos inputProps de cada render
// (calculateMetadata) — o default abaixo só existe pro Studio/preview abrir algo válido.
export const RemotionRoot: React.FC = () => {
  return (
    <>
    <Composition
      id="captions"
      component={Captions}
      durationInFrames={90}
      fps={30}
      width={1080}
      height={1920}
      defaultProps={defaultCaptionsProps}
      calculateMetadata={({props}) => {
        const p = props as CaptionsProps;
        return {
          durationInFrames: Math.max(1, Math.ceil(p.duration * p.fps)),
          fps: p.fps,
          width: p.width,
          height: p.height,
        };
      }}
    />
    {/* Títulos do Motion: texto da peça por código, por cima do clipe (2026-12-11). */}
    <Composition
      id="titulos"
      component={Titulos}
      durationInFrames={180}
      fps={30}
      width={1080}
      height={1920}
      defaultProps={defaultTitulosProps}
      calculateMetadata={({props}) => {
        const p = props as TitulosProps;
        return {durationInFrames: Math.max(1, Math.ceil(p.duration * p.fps)), fps: p.fps, width: p.width, height: p.height};
      }}
    />
    </>
  );
};
