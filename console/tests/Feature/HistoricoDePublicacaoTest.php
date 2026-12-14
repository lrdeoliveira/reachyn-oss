<?php

namespace Tests\Feature;

use App\Models\Draft;
use App\Models\Tenant;
use App\Scopes\TenantScope;
use App\Services\PublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** O registro do que já foi ao ar não pode ser apagado por um payload montado antes. */
class HistoricoDePublicacaoTest extends TestCase
{
    use RefreshDatabase;

    public function test_payload_montado_antes_ganha_as_entregas_registradas_depois(): void
    {
        $marca = Tenant::factory()->create();
        TenantScope::flushActiveTenantCache();
        $d = Draft::factory()->create(['tenant_id' => $marca->id, 'publish' => ['state' => 'scheduled', 'done' => ['id:1|instagram' => ['id' => 'p1']]]]);

        // A tela montou o envio com o registro antigo...
        $payload = ['state' => 'running', 'done' => PublishService::feitos($d)];
        // ...e o disparo agendado publicou no TikTok antes de o envio gravar.
        Draft::withoutGlobalScopes()->where('id', $d->id)->update(['publish' => json_encode(['state' => 'done', 'done' => [
            'id:1|instagram' => ['id' => 'p1'], 'id:1|tiktok' => ['id' => 'p2'],
        ]])]);

        $final = DB::transaction(fn () => PublishService::comFeitosAtuais($d->id, $payload));

        $this->assertSame(['id:1|instagram', 'id:1|tiktok'], array_keys($final['done']));
        $this->assertSame('running', $final['state']);
    }
}
