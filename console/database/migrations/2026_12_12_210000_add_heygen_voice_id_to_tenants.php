<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 🎙️ VOZ CLONADA NA HEYGEN (2026-12-12): a voz clonada na ElevenLabs já mora em `voice_id`; a da
// HeyGen é de outro provedor (id que só vale nos modelos HeyGen Voice), por isso tem coluna própria.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('heygen_voice_id', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn('heygen_voice_id');
        });
    }
};
