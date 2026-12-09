VETOROS — Corrigir busca por número da OS e seleção de garantia no cadastro

Trabalhe no repositório brasilgb/vetoros. Use o checkout atual como base. Os pontos abaixo foram conferidos no main em 05b16a1. Reproduza os dois problemas, identifique a causa de cada um e aplique correções pontuais, preservando alterações locais existentes.

1. Busca por número na tela Ordens

- Siga o fluxo de resources/js/pages/app/orders/index.tsx e resources/js/components/inputSearch.tsx até OrderController::index.
- Confirme pelo navegador qual GET é enviado ao digitar, pressionar Enter e clicar na lupa. Confira search, filtros ativos e reinício da paginação.
- Reproduza com uma OS existente do tenant. Teste 404, #404 e OS #404 usando o número exibido na tabela (order_number). No código revisado, a consulta trata EAN-13, mas não reconhece explicitamente os prefixos # e OS #.
- Corrija o fluxo preservando a busca por código de barras, cliente, telefone, equipamento e modelo, além do isolamento do tenant e das permissões de acesso às ordens. Se 404 funcionar sem filtros, confirme se algum filtro ativo explica o resultado observado.

2. Cadastro de OS como retorno em garantia

- Reproduza com um cliente que tenha um aparelho cadastrado e uma OS de origem entregue com garantia ativa. Abra Nova OS, selecione o cliente e o aparelho e marque “Esta nova OS é um retorno em garantia de outra OS”.
- Inspecione a chamada app.orders.context-options em resources/js/hooks/use-order-context-options.ts e a renderização em create-order.tsx. Confira o status HTTP, o JSON retornado e os IDs enviados pelo CustomerEquipmentField.
- Confira OrderController::contextOptions, warrantySourceOptions e warrantySourceOrder. Hoje a consulta e a validação usam customer_id e equipment_id. Use o vínculo customer_equipment_id para identificar o aparelho quando disponível. Valide no backend que ele pertence ao cliente e ao tenant. Para OS antigas sem esse vínculo, use apenas um critério de compatibilidade comprovado pelos dados do projeto. Se houver ambiguidade entre dois aparelhos do mesmo tipo, não ofereça a OS como garantia.
- Aplique a mesma regra na listagem e na gravação. Ao trocar cliente ou aparelho, limpe a OS de origem selecionada e descarte resultados de requisições anteriores. Exiba estados distintos de carregamento, falha na consulta e ausência de garantia.
- Revise também o fluxo de edição, que usa o mesmo hook. Preserve o vínculo de um retorno já registrado quando a garantia original vencer, conforme a regra atual.

Validação

- Execute php artisan test --filter=OrderControllerTest. Acrescente testes de regressão pontuais para o que estiver sem cobertura.
- Valide pela interface a busca por número e o cadastro de um retorno vinculado à OS de origem. Confira que uma garantia vencida e uma OS de outro aparelho do mesmo cliente e tipo não aparecem como candidatas. Confira também o bloqueio de vínculo entre tenants.
- Registre em executed.md a causa comprovada de cada falha, os arquivos alterados, os comandos executados e os resultados. Se algum cenário não puder ser reproduzido, informe o que foi verificado e o que ficou pendente.

Faça as correções localmente. Commit, push e deploy ficam para uma etapa posterior.
