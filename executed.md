# Correção de busca de OS e retorno em garantia: resultado da execução

Data: 09/12/2026
SHA-256 de `correio.md`: `0a2f4c89b388a2140e42666531234fdca7a5785c80839ec83244824a623b9053`

O conteúdo de `correio.md` mudou em relação ao último registro, portanto esta solicitação foi executada localmente. Não foram feitos commit, push ou deploy.

## Diagnóstico e correções

### Busca por número da OS

- **Causa comprovada:** `InputSearch` já envia o GET ao pressionar Enter e ao clicar na lupa, preservando os filtros existentes e removendo `page`; o backend só convertia EAN-13 em `order_number`. As entradas `#404` e `OS #404` chegavam corretamente como `search`, mas eram comparadas literalmente contra a coluna numérica.
- **Correção:** `OrderController::index` agora normaliza `404`, `#404` e `OS #404` (incluindo espaços) antes da comparação por `order_number`, sem alterar as buscas por EAN-13, código de barras, cliente, telefone, equipamento ou modelo. Os filtros ativos continuam compondo a mesma consulta, logo ainda podem excluir uma OS válida.

### Retorno em garantia

- **Causa comprovada:** o seletor de aparelho envia `customer_equipment_id`, mas `context-options`, a lista de candidatos e a validação na gravação usavam apenas `customer_id` e `equipment_id`. Assim, duas unidades do mesmo tipo do mesmo cliente eram indistinguíveis.
- **Correção backend:** a seleção e a validação passam a usar `customer_equipment_id`, validando cliente, tipo e tenant. Uma OS legada sem o vínculo só é considerada quando há no máximo um aparelho daquele tipo para o cliente; se houver ambiguidade, ela não é oferecida nem pode ser gravada por requisição direta. Garantias vencidas continuam excluídas. Um retorno já registrado preserva sua origem durante a edição, mesmo após o vencimento, conforme a regra anterior.
- **Correção frontend:** o hook envia `customer_equipment_id`, descarta respostas antigas por versão de requisição e informa carregamento, falha e ausência de candidatas separadamente. A troca de cliente ou aparelho limpa a OS de origem selecionada, tanto no cadastro quanto na edição.

## Arquivos alterados

- `app/Http/Controllers/App/OrderController.php`
- `app/Http/Requests/OrderRequest.php`
- `resources/js/hooks/use-order-context-options.ts`
- `resources/js/pages/app/orders/create-order.tsx`
- `resources/js/pages/app/orders/edit-order.tsx`
- `tests/Feature/App/OrderControllerTest.php`
- `tests/Feature/App/OrderPerformanceTest.php`

## Validação executada

| Comando | Resultado |
| --- | --- |
| `php artisan test --filter=OrderControllerTest` | 48 testes aprovados, 289 asserções |
| `php artisan test --filter=OrderPerformanceTest` | 8 testes aprovados, 50 asserções |
| `npx tsc --noEmit` | aprovado, sem erros |
| `vendor/bin/pint --test app/Http/Controllers/App/OrderController.php app/Http/Requests/OrderRequest.php tests/Feature/App/OrderControllerTest.php tests/Feature/App/OrderPerformanceTest.php` | aprovado |
| `git diff --check` | aprovado |

Os testes adicionados cobrem `404`, `#404`, `OS #404`, garantia do aparelho selecionado, exclusão de garantia vencida, exclusão de outra unidade do mesmo tipo, bloqueio de `customer_equipment_id` entre tenants e bloqueio da gravação direta de uma origem de outro aparelho.

## Pendência de interface

Não foi feita homologação manual em navegador com uma base local populada e uma sessão de tenant real nesta execução. O fluxo foi validado por requisições feature e pela checagem TypeScript; a validação manual continua recomendada antes de publicar.
