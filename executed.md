# Busca por número da OS e busca da OS de origem em garantia: resultado da execução

Data: 09/12/2026
SHA-256 de `correio.md`: `6f967e2388723c2ec15938228d86487e0eeb5853efb281f50fbd4b73bd5f4379`

O `correio.md` mudou em relação à versão commitada (a73c1dd3), então a solicitação foi executada localmente. Não houve commit, push nem deploy.

## 1. Busca por número da OS na tela Ordens

### Causas reproduzidas

- **Busca por OR:** `OrderController::index` juntava `order_number`, CPF/CNPJ, telefone, WhatsApp, cliente, equipamento e modelo com `OR`. Assim, `404` trazia também as OS de clientes cujo documento ou telefone contém `404`. O teste novo reproduz isso no modo "Busca geral".
- **Colisão com EAN-13:** `Ean13::normalize` completa a entrada com zeros à esquerda. Por isso `406` virava o EAN-13 válido `0000000000406`, que corresponde à OS **40**, e a busca procurava a OS 40 em vez da 406. Cerca de 1 em cada 10 números curtos caía nessa colisão.

### Correção

- Criei `App\Support\OrderNumberSearch`. Ele normaliza `404`, `#404`, `OS #404` e `OS 404`. Uma entrada só é lida como etiqueta EAN-13 quando tem 12 ou 13 dígitos, que é o tamanho de uma leitura do leitor.
- `index` aceita `search_mode`:
  - `number` ("Nº da OS"): busca só por `order_number = N`. A consulta continua dentro do tenant (escopo global) e de `scopeOrdersQuery`, ou seja, das permissões do técnico. Uma entrada inválida não retorna resultados.
  - `general` ("Busca geral"): é o padrão quando o parâmetro falta, por exemplo nos links pelo nome do cliente. Mantém CPF/CNPJ, telefone, cliente, equipamento, modelo e o fluxo do leitor EAN-13, já sem a colisão.
- Quando a busca não acha nada e há um status ou filtro ativo, o backend conta as OS que a busca encontraria sem o filtro e envia o total em `searchHiddenByFilters`. A tela avisa que a OS existe mas está fora do filtro e oferece o link "Buscar sem filtros".
- `InputSearch` ganhou as props opcionais `modes` e `implicitMode`, que adicionam o seletor ao lado do campo. Ao trocar de modo, a busca é refeita. Como antes, a busca remove `page` e mantém `status` e `filter`. As outras 48 telas que usam o componente não mudaram.

## 2. Busca da OS de origem no retorno em garantia

### Causas reproduzidas

Consultei a produção só com contagens agregadas, sem dados de clientes:

| Verificação | Resultado |
| --- | --- |
| OS entregues (status 10) | 1007 |
| … sem `warranty_days` e, portanto, sem `warranty_expires_at` | **1000** (520 delas entregues nos últimos 90 dias) |
| OS com garantia vigente no total | 5 (2 com `customer_equipment_id`, 3 legadas) |
| OS legadas (sem `customer_equipment_id`) | 609 de 1205 |
| Clientes com 2 ou mais aparelhos do mesmo tipo | 51 |
| OS vinculadas cujo `model` é igual a "marca modelo" do aparelho | 531 de 596 |

- **Causa principal (datas):** quase todas as OS entregues foram salvas com o campo "Garantia em dias" vazio. Sem `warranty_expires_at`, a regra correta as exclui. O vínculo com o aparelho, os filtros de OS em andamento e o limite não explicam esses casos. Antes, a tela mostrava apenas "Não há OS entregue com garantia ativa", sem dizer o motivo.
- **Limite da consulta:** a lista só trazia as 50 candidatas mais recentes (`CONTEXT_OPTIONS_LIMIT`) e não havia busca no servidor, então uma candidata mais antiga não podia ser encontrada.
- **Vínculo de OS legadas:** a regra anterior aceitava uma OS legada sempre que o cliente tinha no máximo um aparelho do tipo. Isso não prova que se trata do mesmo aparelho físico. O formulário grava em `orders.model` a "marca modelo" do aparelho escolhido, como mostram os 531 de 596 casos da tabela, e esse dado serve de evidência.

### Correção

- **Busca no backend:** `context-options` aceita `warranty_search` (`404`, `#404`, `OS #404`). O filtro por `order_number` roda sobre todas as candidatas elegíveis, antes do limite. A resposta também traz `warrantySourceLookup` com o motivo quando a OS não é elegível: `no_warranty`, `expired` (com a data), `not_delivered`, `other_equipment`, `legacy_unproven`, `same_order`, `not_found` ou `invalid`. Só OS do próprio cliente são descritas; qualquer outra, inclusive de outro tenant, aparece como `not_found`.
- **Regra de OS legada (vale para a lista e para a gravação):** a regra passa por `warrantySourceQuery` e, portanto, também por `warrantySourceOrder`. Uma OS sem `customer_equipment_id` só é aceita quando o `model` gravado nela não está vazio, é igual (sem diferenciar maiúsculas nem considerar espaços nas pontas) a "marca modelo" ou ao modelo do aparelho selecionado, e não corresponde a nenhum outro aparelho do mesmo cliente e tipo. Sem modelo, ou com ambiguidade, a OS não é oferecida e é recusada na gravação. `customer_equipment_id` continua sendo a identidade principal; `equipment_id` é só o tipo.
- **Frontend:** criei o componente `WarrantySourcePicker`, usado em Nova OS e em Editar OS. Ele tem um campo de busca pelo número e o seletor "OS de origem", com número, modelo e vencimento da garantia em cada opção. A opção escolhida continua visível quando uma nova busca não a inclui. Os estados são distintos: carregando (inclusive durante o debounce), falha da consulta, ausência de candidata e motivo da recusa. Por exemplo: "A OS #501 foi entregue sem prazo de garantia (campo 'Garantia em dias' vazio). Informe o prazo nela para poder vinculá-la."
- **Hook `useOrderContextOptions`:** descarta de imediato o resultado anterior a cada troca de cliente, aparelho ou número. Trocar cliente ou aparelho limpa a origem selecionada (como antes) e também a busca.
- **Edição:** um retorno já gravado continua exibido como vínculo permanente. `warrantySourceQuery` ainda preserva `warranty_source_order_id` mesmo depois do vencimento ou se o aparelho legado ficar ambíguo.

## Arquivos alterados

- `app/Support/OrderNumberSearch.php` (novo)
- `app/Http/Controllers/App/OrderController.php`
- `resources/js/components/inputSearch.tsx`
- `resources/js/components/orders/warranty-source-picker.tsx` (novo)
- `resources/js/hooks/use-order-context-options.ts`
- `resources/js/pages/app/orders/index.tsx`
- `resources/js/pages/app/orders/create-order.tsx`
- `resources/js/pages/app/orders/edit-order.tsx`
- `tests/Feature/App/OrderControllerTest.php`

Para ver o diff completo: `git diff` (arquivos rastreados) e `git status` (os dois arquivos novos).

## Testes novos

- `number mode matches only the order number and ignores customer documents`: OS nº 404 e outra OS de um cliente com CPF e telefone contendo 404. No modo "Nº da OS", `404`, `#404`, `OS #404` e ` os 404 ` trazem só a 404. A "Busca geral" traz as duas.
- `short numbers are not read as padded ean 13 labels`: `406` encontra a OS 406, não a 40, nos dois modos; o EAN-13 completo da OS 40 continua funcionando.
- `number search reports an order hidden by the active status filter`
- `warranty search by number reaches candidates beyond the initial list`: com 55 candidatas, a lista inicial traz 50 e a busca `OS #1001` encontra a mais antiga.
- `warranty search explains why an order is not eligible`: cobre sem garantia, vencida, não entregue, outro aparelho, outro cliente e entrada inválida.
- `legacy warranty source requires a model that identifies only the selected device`: valida a lista e a gravação (aceita a OS comprovada; recusa a de outro aparelho e a sem modelo).
- `warranty return cannot link a source order from another tenant`: valida a lista e a gravação.

## Validação executada

Os testes rodaram em uma cópia do working tree no scratchpad, com MySQL 8.4 descartável e a imagem `vetoros:main-a73c1dd3`.

| Comando | Resultado |
| --- | --- |
| `php vendor/bin/pest --filter=OrderControllerTest` (equivale a `php artisan test --filter=OrderControllerTest`) | **55 aprovados**, 440 asserções |
| `php vendor/bin/pest --filter="OrderPerformanceTest\|Order"` | 241 aprovados, 1 ignorado, 1425 asserções |
| `vendor/bin/pint --test` (controller, OrderNumberSearch, teste) | aprovado |
| `npx tsc --noEmit` | aprovado |
| `npx eslint` (inputSearch, picker, hook) | aprovado |
| `npx prettier --check` (inputSearch, picker, hook, index) | aprovado |
| `npx vite build` | aprovado |
| `git diff --check` | aprovado |

Problemas que já existiam e não foram tocados: o `eslint` aponta `no-explicit-any` em `orders/index.tsx`, e o `prettier` já reprovava `create-order.tsx` e `edit-order.tsx` no HEAD. Para não gerar ruído no diff, esses dois arquivos não foram reformatados.

## Pendências

- **Validação pela interface:** não foi feita. O app em produção roda a imagem anterior, e esta correção ficou só local, sem deploy. Também não li dados de tenants para montar o cenário real. Depois do deploy, confira:
  1. Em Ordens, no modo "Nº da OS", busque `404` com e sem filtro de status.
  2. Em Nova OS, marque retorno em garantia, busque a OS de origem pelo número e salve.
- **Dado operacional:** 1000 das 1007 OS entregues não têm "Garantia em dias". Elas só poderão ser origem depois que o prazo for informado nelas; ao salvar a OS, o vencimento é recalculado a partir da data de entrega. A tela agora explica esse motivo. Se o correto for adotar um prazo padrão por tenant, isso é uma decisão de negócio a tomar.
- **OS legadas:** das 3 OS legadas com garantia vigente, nenhuma tem aparelho cadastrado para o cliente no tipo correspondente. Elas só serão aceitas quando o aparelho for cadastrado com "marca modelo" igual ao modelo gravado na OS.
- `correio.md.save` é um arquivo vazio, sem rastreamento no git, que já estava no diretório. Não mexi nele.
