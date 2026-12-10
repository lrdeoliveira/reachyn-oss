<?php

namespace App\Services;

use App\Models\Profile;
use App\Models\ZernioKey;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * CONTA PRÓPRIA (2026-12-08): org que ligou a conta Zernio dela (ZernioOAuth) tem os perfis criados
 * lá, e nenhuma conta própria entra no pool dos outros clientes.
 *
 * Distribui os perfis de publicação entre as contas Zernio do operador para gastar primeiro as
 * redes GRÁTIS (2 por conta; 4 contas = 8 redes sem custo).
 *
 * Regras:
 *  1. Perfil NOVO vai para a conta ativa com mais vagas grátis livres (empate: a mais antiga).
 *     Vaga livre = free_slots − redes já conectadas naquela conta.
 *  2. Sem vaga grátis em lugar nenhum → conta marcada como principal (a paga). Sem principal
 *     marcada → a chave original. Sem nenhuma das duas → a primeira conta ativa.
 *  3. Ao conectar uma rede, o perfil MUDA de conta se (a) a conta dele está pausada por falta de
 *     pagamento, ou (b) ele ainda não tem rede nenhuma e a conta dele lotou, e existe outra com vaga.
 *     Perfil com rede numa conta lotada fica onde está: a rede nova sai paga ali (o Zernio não move
 *     rede entre contas). A cobrança do cliente não muda: continua por rede conectada.
 */
class ZernioPool
{
    public function __construct(private ZernioService $zernio) {}

    /** Vagas grátis da conta (a original segue o padrão do Zernio: 2). */
    private function vagas(int $conta): int
    {
        if ($conta === ZernioService::LEGACY) {
            return (int) config('services.zernio.legacy_free_slots', 2);
        }

        return (int) (ZernioKey::find($conta)?->free_slots ?? 0);
    }

    /**
     * Situação de uma conta: redes em uso, vagas grátis livres e se responde.
     *
     * @return array{usadas:int|null,livres:int,status:string}
     */
    public function situacao(int $conta): array
    {
        try {
            $usadas = count($this->zernio->contasDeRede($conta));
        } catch (\Throwable $e) {
            return ['usadas' => null, 'livres' => 0, 'status' => ZernioService::pausada($e) ? 'pausada' : 'erro'];
        }

        return ['usadas' => $usadas, 'livres' => max(0, $this->vagas($conta) - $usadas), 'status' => 'ok'];
    }

    /** Conta que deve receber o próximo perfil (regras 1 e 2). */
    public function contaParaNovoPerfil(?int $evitar = null): int
    {
        $melhor = null;
        $melhorLivres = 0;
        foreach (ZernioKey::doOperador()->where('is_active', true)->orderBy('id')->get() as $k) {
            if ($k->id === $evitar) {
                continue;
            }
            $livres = $this->situacao($k->id)['livres'];
            if ($livres > $melhorLivres) {
                $melhor = $k->id;
                $melhorLivres = $livres;
            }
        }
        if ($melhor !== null) {
            return $melhor;
        }

        $principal = ZernioKey::doOperador()->where('is_active', true)->where('is_primary', true)->orderBy('id')->value('id');
        if ($principal && $principal !== $evitar) {
            return (int) $principal;
        }
        if ($evitar !== ZernioService::LEGACY && in_array(ZernioService::LEGACY, $this->zernio->contas(), true)) {
            return ZernioService::LEGACY;
        }
        $primeira = ZernioKey::doOperador()->where('is_active', true)->where('id', '!=', $evitar)->orderBy('id')->value('id');
        if ($primeira) {
            return (int) $primeira;
        }

        throw new RuntimeException('Nenhuma conta Zernio disponível.');
    }

    /**
     * Cria o profile no Zernio na conta escolhida pelas regras.
     *
     * @return array{id:string,zernio_key_id:int|null}
     */
    public function criarProfile(string $nome, ?int $evitar = null, ?int $orgId = null): array
    {
        // Cliente com conta própria ligada: o perfil nasce nela (as redes usam as vagas grátis dele).
        $propria = ZernioKey::daOrganizacao($orgId);
        $conta = $propria && $propria->id !== $evitar ? $propria->id : $this->contaParaNovoPerfil($evitar);
        $id = $this->zernio->createProfile($nome, 'Reachyn', $conta);

        return ['id' => $id, 'zernio_key_id' => $conta === ZernioService::LEGACY ? null : $conta];
    }

    /**
     * Garante que o perfil está numa conta onde dá para conectar rede (regra 3) e que tem profile
     * no Zernio. Devolve o perfil atualizado.
     */
    public function prepararParaConectar(Profile $perfil): Profile
    {
        $orgId = $perfil->tenant()->withoutGlobalScopes()->value('organization_id');
        if (! $perfil->zernio_profile_id) {
            $novo = $this->criarProfile($perfil->name, null, $orgId);
            $this->gravar($perfil, $novo);

            return $perfil;
        }

        $conta = (int) ($perfil->zernio_key_id ?? ZernioService::LEGACY);
        $propria = ZernioKey::daOrganizacao($orgId);
        if ($propria && $conta !== $propria->id) {
            return $this->levarParaContaPropria($perfil, $conta, $propria);
        }
        $atual = $conta === ZernioService::LEGACY ? null : ZernioKey::find($conta);
        if ($atual && $atual->organization_id && ! $atual->is_active) {
            // A conta própria foi desligada: o perfil volta ao pool do operador (lá ele não tem rede).
            $novo = $this->criarProfile($perfil->name, $conta);
            Log::info('Zernio: perfil saiu da conta própria desligada', ['perfil' => $perfil->id, 'de' => $conta]);
            $this->gravar($perfil, $novo);

            return $perfil;
        }
        $sit = $this->situacao($conta);
        $pausada = $sit['status'] === 'pausada';
        $redesDoPerfil = $pausada ? null : count($this->zernio->listAccounts($perfil->zernio_profile_id));
        $lotadaEVazio = ! $pausada && $sit['status'] === 'ok' && $sit['livres'] === 0 && $redesDoPerfil === 0;

        if (! $pausada && ! $lotadaEVazio) {
            return $perfil;
        }

        try {
            $destino = $this->contaParaNovoPerfil($conta);
        } catch (RuntimeException) {
            return $perfil; // não há para onde ir: segue na conta atual
        }
        // Perfil vazio só muda se o destino tiver vaga grátis de verdade (senão é trocar paga por paga).
        if ($lotadaEVazio && $this->situacao($destino)['livres'] === 0) {
            return $perfil;
        }

        $antigo = $perfil->zernio_profile_id;
        $novoId = $this->zernio->createProfile($perfil->name, 'Reachyn', $destino);
        Log::info('Zernio: perfil mudou de conta', [
            'perfil' => $perfil->id, 'de' => $conta, 'para' => $destino, 'motivo' => $pausada ? 'pausada' : 'lotada',
        ]);
        if (! $pausada) {
            try {
                $this->zernio->deleteProfile($antigo); // vazio: não perde rede nenhuma
            } catch (\Throwable $e) {
                Log::warning('Zernio: não apagou o profile antigo vazio', ['profile' => $antigo, 'error' => $e->getMessage()]);
            }
        }
        $this->gravar($perfil, ['id' => $novoId, 'zernio_key_id' => $destino === ZernioService::LEGACY ? null : $destino]);

        return $perfil;
    }

    /**
     * Cliente ligou a conta própria: o perfil que ainda não tem rede muda para ela. Perfil com rede no
     * pool fica onde está (o Zernio não move rede entre contas); a próxima rede dele sai no pool.
     */
    private function levarParaContaPropria(Profile $perfil, int $conta, ZernioKey $propria): Profile
    {
        try {
            $redes = count($this->zernio->listAccounts($perfil->zernio_profile_id));
        } catch (\Throwable) {
            $redes = 0; // conta antiga fora do ar/pausada: nada a perder lá
        }
        if ($redes > 0) {
            return $perfil;
        }
        $antigo = $perfil->zernio_profile_id;
        $novoId = $this->zernio->createProfile($perfil->name, 'Reachyn', $propria->id);
        Log::info('Zernio: perfil foi para a conta própria do cliente', ['perfil' => $perfil->id, 'de' => $conta, 'para' => $propria->id]);
        try {
            $this->zernio->deleteProfile($antigo);
        } catch (\Throwable $e) {
            Log::warning('Zernio: não apagou o profile antigo vazio', ['profile' => $antigo, 'error' => $e->getMessage()]);
        }
        $this->gravar($perfil, ['id' => $novoId, 'zernio_key_id' => $propria->id]);

        return $perfil;
    }

    /** Grava o profile novo no perfil e, se for o padrão, no espelho tenants.zernio_profile_id. */
    private function gravar(Profile $perfil, array $novo): void
    {
        $antigo = $perfil->zernio_profile_id;
        $perfil->update(['zernio_profile_id' => $novo['id'], 'zernio_key_id' => $novo['zernio_key_id']]);
        $tenant = $perfil->tenant()->withoutGlobalScopes()->first();
        if ($tenant && ($perfil->is_default || ($antigo && $tenant->zernio_profile_id === $antigo))) {
            $tenant->update(['zernio_profile_id' => $novo['id']]);
        }
    }
}
