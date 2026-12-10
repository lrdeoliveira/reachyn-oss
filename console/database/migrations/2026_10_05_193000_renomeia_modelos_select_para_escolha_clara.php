<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Atualiza o display_name dos modelos no catálogo (gen_models) para nomes
 * autoexplicativos que indicam a função técnica e principal vocação do modelo.
 *
 * Resolve o problema de selects confusos (ex.: "gemini-2.5-flash-image", "mmx", "cursor")
 * permitindo ao operador escolher o motor exato para qualidade máxima, consistência
 * de personagem ou rascunho rápido.
 */
return new class extends Migration
{
    private const RENOMEACOES = [
        // Imagem
        'img-google-nano2' => 'Nano Banana 2 (Qualidade Máxima · Fotorrealismo)',
        'img-cli-mmx' => 'MiniMax (Consistência de Personagem)',
        'img-cli-cursor' => 'Cursor (Rascunho Rápido · Assinatura)',
        'img-referencia' => 'MiniMax Âncora (Referência i2i)',
        'img-padrao' => 'MiniMax API (Contingência)',

        // Vídeo
        'vid-premium' => 'Veo 3.1 (Cinematográfico + Áudio Nativo)',
        'vid-mmx-cli' => 'Hailuo 2.3 (Movimento Humano · Físicas)',
        'vid-simples' => 'Hailuo 2.3 API (Contingência)',
        'vid-lipsync' => 'OmniHuman 1.5 (Fala Sincronizada · Lip Sync)',
        'vid-cinema-pro' => 'Kling 3.0 (Cinema Pro · Continuidade)',

        // Texto
        'txt-google-flash' => 'Gemini 3.8 Flash (Roteiro e Pesquisa Profunda)',
        'txt-cursor' => 'Cursor Agent (Criação de Conteúdo · Roteiro)',
        'txt-rapido' => 'MiniMax (Texto Rápido · Síntese)',

        // Áudio
        'audio-narracao' => 'ElevenLabs (Voz HD · Emoção)',
        'audio-mmx-tts' => 'MiniMax TTS (Voz Rápida · Assinatura)',
    ];

    public function up(): void
    {
        $agora = now();

        foreach (self::RENOMEACOES as $slug => $nome) {
            DB::table('gen_models')
                ->where('slug', $slug)
                ->update([
                    'display_name' => $nome,
                    'updated_at' => $agora,
                ]);
        }
    }

    public function down(): void
    {
        $reversao = [
            'img-google-nano2' => 'Nano Banana (Google)',
            'img-cli-mmx' => 'mmx',
            'img-cli-cursor' => 'cursor',
            'img-referencia' => 'Referência (ancoragem)',
            'img-padrao' => 'image-01 (API)',
            'vid-premium' => 'Veo 3.1 (Google AI Studio)',
            'vid-mmx-cli' => 'Hailuo 2.3 (3 vídeos/dia)',
            'vid-simples' => 'MiniMax Hailuo API (Contingência)',
            'vid-lipsync' => 'Fala sincronizada',
            'vid-cinema-pro' => 'Cinema Pro',
            'txt-google-flash' => 'Flash (Google AI Studio)',
            'txt-cursor' => 'Cursor Agent (Assinatura)',
            'txt-rapido' => 'MMX (Assinatura)',
            'audio-narracao' => 'Narração',
            'audio-mmx-tts' => 'Narração MMX (Assinatura)',
        ];

        foreach ($reversao as $slug => $nome) {
            DB::table('gen_models')
                ->where('slug', $slug)
                ->update([
                    'display_name' => $nome,
                    'updated_at' => now(),
                ]);
        }
    }
};
