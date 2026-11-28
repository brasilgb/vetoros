# Merge da abrasil-auth-ux-03 na main: resultado da execução

Data: 15/11/2026
SHA-256 de `correio.md`: `9ba31e6ca39c1e3d09c0c8c255d876d69f3eab73286b9e28b9c0afe3ccf021ef`

O `correio.md` **não mudou**: continua sendo a VETOROS-PERFORMANCE-OS-04 (remoção da consulta pública de OS), já executada em 13/11. Esta execução não veio do correio; foi pedida diretamente: concluir a remoção do portal na branch `abrasil-auth-ux-03`, commitar, enviar, fazer o merge na `main` e publicar. O relatório anterior (OS-04) foi substituído por este; o detalhe dele continua em `docs/VETOROS-PERFORMANCE-OS-04.md`.

## Resultado

**Código integrado e enviado ao GitHub. Deploy NÃO executado**: a máquina de trabalho não tem acesso SSH à VPS. A produção continua na versão anterior.

| Etapa | Estado |
| --- | --- |
| Conclusão da remoção do portal na branch | Feita, commit `57c34d72` |
| Push da `abrasil-auth-ux-03` | Feito |
| Merge na `main` | Feito, commit `476e6a2a` |
| Push da `main` | Feito |
| Deploy na VPS | Pendente (sem acesso) |
| Limpeza de imports no `EventServiceProvider` | Feita no working tree, **ainda sem commit** |

## Auditoria

- **Trabalho encontrado na branch:** 52 arquivos não commitados removendo o portal público da OS (rotas `/os/{token}`, `OsController`, páginas `serviceorders`, chave de acesso, eventos de confirmação do cliente).
- **Duplicidade descoberta no merge:** a `main` já havia removido a consulta pública em 13/11 (commit `b39229f0`, OS-04), com implementação própria. As duas linhas divergiram em 24/10 e refizeram em paralelo a remoção do portal, a orientação de `identificador_invalido` da Efí e os textos dos modelos de WhatsApp. O merge direto gerou 25 arquivos em conflito.
- **Suíte antes dos ajustes na branch:** 857 passando e 9 falhando, todas com "O campo técnico é obrigatório." (regra de `OrderRequest`, sem relação com o portal).

## Decisões

1. **Conflitos resolvidos a favor da `main`** em todos os trechos conflitantes (`-X ours`), por ser a versão já validada na OS-04. Ficaram da `main`:
   - `/os/*` respondendo HTTP 410 com página estática;
   - `withoutRemovedPlaceholders` para descartar linhas com `{{ link_os }}`;
   - textos dos modelos de WhatsApp e dos e-mails;
   - tela de verificações da Efí (`verifications`);
   - `correio.md` e `executed.md`.
2. **Mantido o que só existia na branch:** login e cadastro padronizados (ABRASIL-AUTH-UX), validação de telefone do WhatsApp (`isValidWhatsappPhone`), envio da fatura SaaS após o pagamento, aviso com foco no primeiro campo inválido na edição da OS.
3. **Textos da branch descartados:** as mensagens ao cliente escritas na branch (por exemplo "Responda com uma nota de 1 a 5") não entraram; valem as da `main`.
4. **Teste descartado:** `tests/Feature/RemovedOrderPortalTest.php` esperava 404 onde a `main` responde 410. O caso já é coberto por `OrderPerformanceOs04Test`.
5. **Colunas legadas mantidas** no banco, por decisão explícita: `tracking_token`, `public_access_key`, `public_access_key_hash`, `public_order_access_key_required`.
6. **Regra do técnico inalterada:** os 9 testes foram corrigidos enviando um técnico nos payloads, sem mexer em `OrderRequest`.

## O que foi alterado

Na branch, antes do commit `57c34d72`:

- `resources/js/pages/app/orders/edit-order.tsx`: fechamento de um `<div>` que impedia a compilação.
- `app/Http/Controllers/App/ReportController.php` e `TechnicianScheduleController.php`: `tracking_token` retirado dos dados enviados às telas.
- `database/seeders/DatabaseSeeder.php`: modelo padrão de WhatsApp sem `{{ link_os }}`.
- `tests/Feature/App/FinancialIntegrityClosureTest.php`, `OrderCommunicationTest.php`, `OrderFinancialClosureTest.php`, `OrderFinancialIntegrityTest.php`: payloads com técnico.
- Pint em `EventServiceProvider.php`, `OrderBudgetService.php`, `IntelHomologationTest.php` e `OrderBudgetVersioningTest.php`.

No merge (`476e6a2a`):

- `resources/js/pages/app/orders/edit-order.tsx`: import de `toastWarning` recolocado.
- `resources/js/components/WhatsAppButtonProps.tsx`: import de `isValidWhatsappPhone` recolocado.
- `tests/Feature/App/OrderControllerTest.php`: texto esperado alinhado ao da `main` ("salva na ordem").
- `tests/Feature/RemovedOrderPortalTest.php`: removido.

Depois do merge, ainda sem commit:

- `app/Providers/EventServiceProvider.php`: removidos seis `use` de eventos e listeners do portal cujos arquivos não existem mais. Eram imports sem uso, sem mapeamento de evento; não causavam erro.

O merge também entregou parte da limpeza que a OS-04 deixou como pendência: saíram os eventos e listeners de ações do cliente, `OrderBudgetService::respondAsCustomer` e `OrderStatusService::recordCustomerAction`.

## Testes

Sobre o resultado final (merge mais a limpeza de imports):

- `php artisan test`: **902 passaram, 1 ignorado, 0 falhas** (6.159 asserções).
- `npx tsc --noEmit`: **0 erros**.
- `npm run build`: **concluído**.
- `php artisan event:list` e `php artisan route:list`: carregam sem erro (457 rotas).
- `php scripts/security/secret-guard.php staged`: nada encontrado, nos dois commits.
- `npm run test:js`: **não executou**. O pacote `tsx` não está instalado neste checkout (`ERR_MODULE_NOT_FOUND`).
- Pint: os arquivos PHP alterados nesta execução passam; `CustomerController.php` e `ScheduleController.php` têm apontamentos de estilo anteriores.
- PHPStan: não executado (`vendor/bin/phpstan` não está instalado neste checkout).
- Não houve teste em navegador nem contra WAHA, Efí ou Spedy reais.

## Deploy pendente

A VPS não foi acessada: não há chave SSH nem host configurado nesta máquina. Passos previstos, no diretório da stack na VPS:

1. Backup verificável do banco `vetoros`.
2. Atualizar `gateway/vetoros` para a `main` (`476e6a2a` ou posterior).
3. `docker compose build vetoros` e `php artisan migrate --force`.
4. Recriar `vetoros`, `vetoros-worker` e `vetoros-scheduler` e recarregar o Nginx.

Migrations novas desde 24/10, que rodam se ainda não estiverem aplicadas em produção:

- `2026_10_27_000000_add_availability_to_plans`
- `2026_10_29_110000_add_nfse_numbering_to_fiscal_settings_table`
- `2026_11_13_100000_add_tenant_id_id_index_to_orders`
- `2026_11_13_110000_repoint_order_fiscal_document_urls`

Não foi conferido o nome do serviço do MySQL nem o do banco no `docker-compose.yml` de produção.

## Pendências

1. **Executar o deploy** na VPS, conforme a seção acima.
2. **Commitar e enviar** a limpeza de imports do `EventServiceProvider`.
3. **Instalar `tsx`** para os testes de `tests/js` voltarem a rodar; `isValidWhatsappPhone` segue sem teste próprio no frontend.
4. **Migration de remoção das colunas legadas**, quando esta versão estiver estável em produção. A OS nova ainda grava `tracking_token`.
5. **Avaliação do cliente:** sem o portal, não há canal para o cliente registrar a nota; o registro é manual pela equipe.
6. **Homologação real** de WhatsApp (WAHA) com celular válido, fixo, número sem WhatsApp e sessão desconectada, pendente desde a VETOROS-WHATSAPP-01.
7. **Pendências herdadas da OS-03 e da OS-04:**
   - rotacionar a senha do banco exposta no histórico do Git;
   - medir o buffer pool do MySQL na VPS;
   - confirmar p50 e p95 em produção;
   - remover o banco local de carga `vetoros_perf_os03`, se não for mais usado.
8. **Branch `abrasil-auth-ux-03`:** continua existindo, local e no GitHub; pode ser apagada depois do deploy.
