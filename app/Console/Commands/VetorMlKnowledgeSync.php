<?php

namespace App\Console\Commands;

use App\Models\Admin\HelpTopic;
use App\Models\VetorMlKnowledgeDocument;
use App\Models\VetorMlKnowledgeOutbox;
use App\Services\VetorMl\KnowledgeSync;
use App\Services\VetorMl\ManualTopicPayload;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Sincronização do manual com o VetorML (VETORML-13).
 *
 * Sem opções: mostra o estado (eventos, documentos, falhas), sem conteúdo.
 * --publish: envia os eventos vencidos (agendado a cada minuto) e limpa eventos antigos já resolvidos.
 * --full: gera eventos de todos os tópicos (upsert) e de exclusão dos documentos sincronizados sem tópico local;
 *         o VetorML deduplica por hash, então só o que mudou é reprocessado. Também recupera um restore de backup.
 * --reconcile: também exclui do VetorML documentos da base que não existem mais como tópico.
 * --retry-failed: devolve à fila os eventos que falharam.
 * --dry-run: com --full e/ou --reconcile, só mostra o que seria feito (nada é gravado nem enviado).
 */
class VetorMlKnowledgeSync extends Command
{
    protected $signature = 'vetorml:knowledge-sync
        {--publish : Envia os eventos vencidos}
        {--full : Sincronização integral do manual}
        {--reconcile : Remove do VetorML documentos sem tópico correspondente}
        {--retry-failed : Devolve à fila os eventos com falha}
        {--dry-run : Com --full/--reconcile, só mostra o que seria feito}';

    protected $description = 'Sincroniza o manual com a base de conhecimento do VetorML (VETORML-13)';

    public function handle(KnowledgeSync $sync): int
    {
        if ($this->option('dry-run')) {
            return $this->dryRun($sync);
        }

        if (! KnowledgeSync::enabled() || ! $sync->configured()) {
            $this->warn('Sincronização desligada ou incompleta (VETORML_KNOWLEDGE_SYNC_ENABLED, URL, BASE_ID e token).');

            return $this->option('publish') ? self::SUCCESS : $this->status();
        }

        if ($this->option('retry-failed')) {
            $count = VetorMlKnowledgeOutbox::query()->where('status', VetorMlKnowledgeOutbox::FAILED)
                ->update(['status' => VetorMlKnowledgeOutbox::PENDING, 'attempts' => 0, 'available_at' => now(), 'error' => null]);
            $this->info("{$count} evento(s) devolvidos à fila.");
        }

        if ($this->option('full') || $this->option('reconcile')) {
            $this->full($sync);
        }

        if ($this->option('reconcile') && ! $this->reconcile($sync, false)) {
            return self::FAILURE;
        }

        if ($this->option('publish') || $this->option('full') || $this->option('reconcile') || $this->option('retry-failed')) {
            $totals = $this->drain($sync);
            $this->prune();
            if (! $this->option('publish') || array_sum($totals) > 0) {
                $this->line('Envio: '.collect($totals)->map(fn ($n, $k) => "{$k}={$n}")->implode(' '));
            }

            return $totals['failed'] > 0 ? self::FAILURE : self::SUCCESS;
        }

        return $this->status();
    }

    /** Simulação: não grava eventos nem envia nada. */
    private function dryRun(KnowledgeSync $sync): int
    {
        if (! $this->option('full') && ! $this->option('reconcile')) {
            $this->error('Use --dry-run com --full e/ou --reconcile.');

            return self::FAILURE;
        }

        [$upserts, $deletes] = $this->plan();
        $this->info('[simulação] Sincronização integral: '.count($upserts).' tópico(s) seriam enviados e '.count($deletes).' exclusão(ões) enfileiradas.');
        foreach ($deletes as $key) {
            $this->line('[simulação] Excluir do VetorML: '.$key);
        }

        if ($this->option('reconcile')) {
            if (! $sync->configured()) {
                $this->warn('[simulação] Reconciliação remota ignorada: integração incompleta.');

                return self::SUCCESS;
            }

            return $this->reconcile($sync, true) ? self::SUCCESS : self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** @return array{0: list<string>, 1: list<string>} chaves a enviar e chaves a excluir */
    private function plan(): array
    {
        $topics = HelpTopic::query()->orderBy('id')->pluck('slug')->map(fn (string $slug) => KnowledgeSync::topicKey($slug))->all();
        $deletes = VetorMlKnowledgeDocument::query()->where('status', '!=', 'deleted')
            ->whereNotIn('document_key', $topics)->orderBy('document_key')->pluck('document_key')->all();

        return [array_values($topics), array_values($deletes)];
    }

    private function full(KnowledgeSync $sync): void
    {
        [, $deletes] = $this->plan();
        $upserts = 0;
        DB::transaction(function () use ($sync, $deletes, &$upserts): void {
            foreach (HelpTopic::query()->orderBy('id')->cursor() as $topic) {
                $sync->record(KnowledgeSync::topicKey($topic->slug), 'upsert', ManualTopicPayload::for($topic));
                $upserts++;
            }
            foreach ($deletes as $key) {
                $sync->record($key, 'delete');
            }
        });
        $this->info("Sincronização integral: {$upserts} tópico(s) e ".count($deletes).' exclusão(ões) enfileirados.');
    }

    private function reconcile(KnowledgeSync $sync, bool $dryRun): bool
    {
        try {
            $remote = $sync->remoteDocuments();
        } catch (Throwable $exception) {
            $this->error('VetorML indisponível para reconciliação ('.class_basename($exception).'). Nada foi removido.');

            return false;
        }

        $expected = HelpTopic::query()->pluck('slug')->map(fn (string $slug) => KnowledgeSync::topicKey($slug))->flip();
        $orphans = collect($remote)->filter(fn (array $doc) => ! $expected->has((string) $doc['external_id']));
        foreach ($orphans as $doc) {
            $this->line(($dryRun ? '[simulação] ' : '').'Remover do VetorML: documento '.$doc['id'].' ('.($doc['external_id'] ?? 'sem external_id').')');
        }
        if (! $dryRun) {
            DB::transaction(function () use ($sync, $orphans): void {
                foreach ($orphans as $doc) {
                    if (filled($doc['external_id'])) {
                        $sync->record((string) $doc['external_id'], 'delete');
                    }
                }
            });
        }
        $this->info('Reconciliação: '.count($remote).' documento(s) no VetorML, '.$orphans->count().' sem tópico correspondente.');

        return true;
    }

    /** @return array<string, int> */
    private function drain(KnowledgeSync $sync): array
    {
        $totals = ['sent' => 0, 'deduplicated' => 0, 'superseded' => 0, 'retry' => 0, 'failed' => 0];
        for ($round = 0; $round < 50; $round++) {
            $stats = $sync->publishDue();
            foreach ($stats as $key => $value) {
                $totals[$key] += $value;
            }
            if (array_sum($stats) === 0 || $stats['retry'] > 0 && $stats['sent'] + $stats['deduplicated'] + $stats['superseded'] === 0) {
                break;
            }
        }

        return $totals;
    }

    private function prune(): void
    {
        VetorMlKnowledgeOutbox::query()
            ->whereIn('status', [VetorMlKnowledgeOutbox::DONE, VetorMlKnowledgeOutbox::SUPERSEDED])
            ->where('processed_at', '<', now()->subDays(max(1, (int) config('services.vetorml_knowledge.retention_days', 30))))
            ->delete();
    }

    private function status(): int
    {
        $events = VetorMlKnowledgeOutbox::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $documents = VetorMlKnowledgeDocument::query()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $this->table(['Eventos', 'Total'], $events->map(fn ($total, $status) => [$status, $total])->values()->all());
        $this->table(['Documentos', 'Total'], $documents->map(fn ($total, $status) => [$status, $total])->values()->all());

        $oldest = VetorMlKnowledgeOutbox::query()->where('status', VetorMlKnowledgeOutbox::PENDING)->min('created_at');
        $this->line('Pendente mais antigo: '.($oldest ?? '—'));
        $this->line('Última sincronização: '.(VetorMlKnowledgeDocument::query()->max('last_synced_at') ?? '—'));

        $failures = VetorMlKnowledgeDocument::query()->where('failures', '>', 0)->orWhere('status', 'failed')
            ->orderByDesc('updated_at')->limit(20)->get(['document_key', 'status', 'failures', 'last_error', 'synced_version', 'synced_hash']);
        if ($failures->isNotEmpty()) {
            $this->table(['Documento', 'Estado', 'Falhas', 'Erro', 'Versão ativa', 'Hash'], $failures->map(fn ($d) => [
                $d->document_key, $d->status, $d->failures, $d->last_error, $d->synced_version, $d->synced_hash ? substr($d->synced_hash, 0, 12) : '—',
            ])->all());
        }

        return self::SUCCESS;
    }
}
