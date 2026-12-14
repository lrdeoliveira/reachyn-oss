<?php

namespace App\Services\Piloto;

use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Chama um método de controller do estúdio como se fosse a tela, em nome de um usuário.
 *
 * É o mesmo caminho que as tools MCP usam (App\Mcp\Tools\Concerns\CallsStudioController): o
 * piloto NÃO reimplementa cota, validação, anti-SSRF nem escolha de modelo. O que a tela não
 * pode, o piloto também não pode.
 */
class EstudioInterno
{
    /** Marca em nome da qual as chamadas saem (o controller resolve a marca por MarcaAtiva). */
    private ?int $marca = null;

    /**
     * Devolve uma cópia que chama os controllers NA MARCA informada (a do piloto/rascunho/pedido),
     * nunca na marca padrão do usuário. Sem isto o controller cai no `tenant_id` padrão do dono e,
     * numa organização com 2 marcas, grava na marca errada. O TenantScope valida que a marca é da
     * mesma organização do usuário; de outra org é ignorada.
     */
    public function naMarca(int $tenantId): static
    {
        $nova = clone $this;
        $nova->marca = $tenantId;

        return $nova;
    }

    /**
     * @param  class-string  $controller
     * @return array{status:int,ok:bool,dados:array<string,mixed>,erro:string}
     */
    public function chamar(User $user, string $controller, string $metodo, array $payload, string $verbo = 'POST'): array
    {
        $req = Request::create('/piloto-interno/'.$metodo, $verbo, $payload);
        $req->setUserResolver(fn () => $user);
        if ($this->marca !== null) {
            $req->headers->set('X-Tenant-Id', (string) $this->marca);
        }
        try {
            $res = app($controller)->{$metodo}($req);
        } catch (ValidationException $e) {
            return $this->falha(422, (string) collect($e->errors())->flatten()->first());
        } catch (HttpResponseException $e) {
            $res = $e->getResponse();
        } catch (HttpExceptionInterface $e) {
            return $this->falha($e->getStatusCode(), $e->getMessage() ?: 'Pedido recusado.');
        } catch (ModelNotFoundException $e) {
            return $this->falha(404, 'Peça não encontrada.');
        } catch (\Throwable $e) {
            Log::warning('piloto: chamada interna quebrou', ['metodo' => $metodo, 'erro' => $e->getMessage()]);

            return $this->falha(500, 'Erro interno ao chamar o estúdio.');
        }

        $dados = $res instanceof JsonResponse ? (array) $res->getData(true) : [];
        $status = method_exists($res, 'getStatusCode') ? (int) $res->getStatusCode() : 200;
        $ok = $status < 400 && ($dados['ok'] ?? true) !== false;

        return [
            'status' => $status,
            'ok' => $ok,
            'dados' => $dados,
            'erro' => $ok ? '' : (string) ($dados['error'] ?? $dados['message'] ?? ('Pedido recusado (HTTP '.$status.').')),
        ];
    }

    /** @return array{status:int,ok:bool,dados:array<string,mixed>,erro:string} */
    private function falha(int $status, string $erro): array
    {
        return ['status' => $status, 'ok' => false, 'dados' => [], 'erro' => $erro !== '' ? $erro : 'Pedido recusado.'];
    }
}
