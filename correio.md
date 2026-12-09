VETOROS — Corrigir busca por número da OS e busca da OS de origem em garantia

Trabalhe no checkout atual do VetorOS. Reproduza os dois problemas pela interface e aplique correções pontuais.

1. Busca por número da OS na tela Ordens

Na busca atual, OrderController::index combina order_number, CPF/CNPJ, telefone e outros campos com OR. Portanto, uma busca numérica pode trazer registros de clientes cujos documentos ou telefones contêm os mesmos dígitos.

- Adicione ao campo existente um seletor simples com os modos “Nº da OS” e “Busca geral”.
- Em “Nº da OS”, aceite `404`, `#404` e `OS #404`. Normalize o valor e consulte exclusivamente `order_number` por igualdade, dentro do tenant e das permissões do usuário. Esse é o número exibido na tabela.
- Em “Busca geral”, preserve CPF/CNPJ, telefone, cliente, equipamento e modelo. Preserve também o fluxo existente do leitor EAN-13.
- Ao buscar, volte à primeira página e mantenha os filtros de status selecionados. Se um filtro ativo estiver excluindo a OS entregue, deixe isso visível na interface.
- Valide com uma OS nº 404 e outra OS cujo cliente tenha CPF/CNPJ ou telefone contendo 404. No modo “Nº da OS”, só a OS nº 404 deve aparecer.

2. Busca da OS anterior no cadastro de retorno em garantia

Em Nova OS, ao selecionar o cliente e o aparelho e marcar “Esta nova OS é um retorno em garantia de outra OS”, a OS anterior já entregue e ainda em garantia precisa aparecer no seletor “OS de origem” e ser encontrada pelo número.

- Reproduza com uma OS anterior entregue e com garantia vigente. Confira a requisição `app.orders.context-options`, os IDs enviados e a resposta antes de alterar a regra.
- Rastreie `useOrderContextOptions`, `OrderController::contextOptions`, `warrantySourceOptions` e `warrantySourceOrder`. Confirme se a OS está sendo excluída pelo vínculo com o aparelho, pelas datas, por filtros de ordem em andamento ou pelo limite da consulta.
- Use `customer_equipment_id` para identificar o aparelho do cliente. `equipment_id` representa o tipo. Para OS antigas sem vínculo com o aparelho, confirme como os dados foram gravados e só aceite uma associação que possa ser comprovada. Dois aparelhos do mesmo tipo não podem compartilhar garantia por engano.
- Faça a busca pelo número da OS de origem consultar o backend entre todas as candidatas elegíveis, inclusive as que ficaram fora da lista inicial. Mostre o número e a data de vencimento da garantia em cada opção.
- Aplique a mesma regra ao listar e ao salvar. Ao trocar cliente ou aparelho, limpe a origem selecionada. Diferencie carregamento, falha da consulta e ausência de garantia elegível. Preserve o vínculo já gravado ao editar um retorno cuja garantia venceu depois.

Validação

- Rode `php artisan test --filter=OrderControllerTest`.
- Pela interface, encontre uma OS entregue e em garantia pelo número e salve um retorno vinculado a ela.
- Confira que uma OS vencida, uma OS de outro aparelho do mesmo tipo e uma OS de outro tenant não aparecem como candidatas nem podem ser vinculadas pelo backend.
- Registre em `executed.md` as causas reproduzidas, o diff aplicado e os resultados dos testes. Faça a correção localmente. Commit, push e deploy ficam para outra etapa.
