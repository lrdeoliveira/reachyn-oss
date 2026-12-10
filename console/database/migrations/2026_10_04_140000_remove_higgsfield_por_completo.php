<?php

use App\Models\GenModel;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Remove definitivamente todos os modelos legados do provedor Higgsfield
     * do catálogo (gen_models), despoluindo o banco e eliminando qualquer
     * risco de seleção ou alerta de saldo residual.
     */
    public function up(): void
    {
        GenModel::where('provider_model_id', 'like', '%higgsfield%')
            ->orWhere('slug', 'like', 'hf-%')
            ->orWhere('slug', 'like', '%higgsfield%')
            ->delete();
    }

    public function down(): void
    {
        // Operação destrutiva intencional e definitiva. Sem rollback.
    }
};
