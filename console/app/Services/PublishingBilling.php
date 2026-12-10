<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\ZernioKey;

/**
 * Conta redes conectadas da organização (soma as marcas). Sem cobrança.
 */
class PublishingBilling
{
    public function __construct(private ZernioService $zernio) {}

    private function orgProfileIds(Organization $org): array
    {
        $ids = [];
        // Redes na conta própria do cliente (chave dele) não entram na contagem.
        $proprias = ZernioKey::where('organization_id', $org->id)->pluck('id')->all();
        foreach ($org->tenants()->get() as $t) {
            $pids = $t->profiles()->whereNotNull('zernio_profile_id')
                ->where(fn ($q) => $q->whereNull('zernio_key_id')->orWhereNotIn('zernio_key_id', $proprias ?: [0]))
                ->pluck('zernio_profile_id')->all();
            if (! $pids && $t->zernio_profile_id && ! $t->profiles()->exists()) {
                $pids = [$t->zernio_profile_id];
            }
            $ids = array_merge($ids, $pids);
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /** Nº de contas de rede da ORG. -1 = provedor de publicação indeterminado. */
    public function accountCount(Organization $org): int
    {
        $profileIds = $this->orgProfileIds($org);
        if (! $profileIds) {
            return 0;
        }
        try {
            $all = $this->zernio->listAccounts();
        } catch (\Throwable $e) {
            return -1;
        }

        return collect($all)
            ->filter(fn ($a) => in_array($a['profileId']['_id'] ?? null, $profileIds, true))
            ->count();
    }
}
