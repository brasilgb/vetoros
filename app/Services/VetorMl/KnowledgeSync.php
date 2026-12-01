<?php

namespace App\Services\VetorMl;

use App\Jobs\PublishVetorMlKnowledge;
use App\Models\Admin\HelpTopic;
use App\Models\VetorMlKnowledgeDocument;
use App\Models\VetorMlKnowledgeOutbox;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sincronização do manual com o VetorML (VETORML-13), conforme docs/integrations/knowledge-sync.md do VetorML.
 *
 * O MySQL continua sendo a fonte oficial: cada alteração de tópico grava um evento na outbox, na mesma transação.
 * Um job (e o agendador, a cada minuto) envia os eventos pela API interna /v1/knowledge. A versão enviada é o id
 * do evento, nunca abaixo da última aplicada ao documento (restauração de backup). O VetorML recusa versões mais
 * antigas que a já aplicada. Logs registram chave, operação e status HTTP, nunca o conteúdo.
 *
 * Esta classe é igual no VetorOS e no VetorSales; o que muda por aplicação fica em config/services.php
 * (aplicação e documento) e em ManualTopicPayload (formato do tópico).
 */
class KnowledgeSync
{
    public const SOURCE_HELP_TOPIC = 'help_topic';

    private const PUBLISHER_LOCK = 'vetorml:knowledge:publisher';

    public static function enabled(): bool
    {
        return (bool) config('services.vetorml_knowledge.enabled');
    }

    public static function document(): string
    {
        return (string) config('services.vetorml_knowledge.document');
    }

    public static function topicKey(string $slug): string
    {
        return 'manual:'.self::document().':'.$slug;
    }

    /** Chamado pelos eventos do modelo, dentro da transação da alteração. */
    public function recordHelpTopic(HelpTopic $topic, bool $deleted = false): void
    {
        if (! self::enabled()) {
            return;
        }

        $previousSlug = $topic->wasChanged('slug') ? (string) $topic->getPrevious()['slug'] : null;
        if ($previousSlug !== null && $previousSlug !== $topic->slug) {
            $this->record(self::topicKey($previousSlug), 'delete');
        }

        if ($deleted) {
            $this->record(self::topicKey($topic->slug), 'delete');

            return;
        }

        if (! $topic->wasRecentlyCreated && ! $topic->wasChanged(ManualTopicPayload::FIELDS)) {
            return;
        }

        $key = self::topicKey($topic->slug);
        $payload = ManualTopicPayload::for($topic);
        if ($this->alreadyRecorded($key, $payload)) {
            return; // reimportação sem mudança real (ex.: JSON reordenado pelo MySQL): nenhum evento novo
        }

        $this->record($key, 'upsert', $payload);
    }

    /** @param array<string, mixed> $payload */
    private function alreadyRecorded(string $key, array $payload): bool
    {
        $hash = hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $last = VetorMlKnowledgeOutbox::query()->where('document_key', $key)->orderByDesc('id')->first(['operation', 'payload_hash']);
        if ($last !== null) {
            return $last->operation === 'upsert' && $last->payload_hash === $hash;
        }

        return VetorMlKnowledgeDocument::query()->where('document_key', $key)->where('status', 'synced')->where('synced_hash', $hash)->exists();
    }

    /** @param array<string, mixed>|null $payload */
    public function record(string $key, string $operation, ?array $payload = null, string $source = self::SOURCE_HELP_TOPIC): VetorMlKnowledgeOutbox
    {
        $json = $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $event = VetorMlKnowledgeOutbox::query()->create([
            'source' => $source,
            'document_key' => $key,
            'operation' => $operation,
            'payload' => $json,
            'payload_hash' => $json === null ? null : hash('sha256', $json),
            'status' => VetorMlKnowledgeOutbox::PENDING,
            'available_at' => now(),
        ]);

        VetorMlKnowledgeDocument::query()->firstOrCreate(
            ['document_key' => $key],
            ['source' => $source, 'status' => 'pending'],
        );

        // Só é despachado após o commit: rollback não deixa job nem evento.
        PublishVetorMlKnowledge::dispatch()->afterCommit();

        return $event;
    }

    /**
     * Envia os eventos vencidos. Por documento, só o evento mais recente é enviado; os anteriores pendentes viram
     * "superseded" (eventos fora de ordem ou concorrentes não restauram conteúdo antigo).
     *
     * @return array<string, int>
     */
    public function publishDue(int $limit = 100): array
    {
        $stats = ['sent' => 0, 'deduplicated' => 0, 'superseded' => 0, 'retry' => 0, 'failed' => 0];
        if (! self::enabled() || ! $this->configured()) {
            return $stats;
        }

        $lock = Cache::lock(self::PUBLISHER_LOCK, 300);
        if (! $lock->get()) {
            return $stats;
        }

        try {
            $keys = VetorMlKnowledgeOutbox::query()
                ->where('status', VetorMlKnowledgeOutbox::PENDING)
                ->where('available_at', '<=', now())
                ->orderBy('id')->limit($limit)->pluck('document_key')->unique();

            foreach ($keys as $key) {
                $latest = VetorMlKnowledgeOutbox::query()->where('document_key', $key)
                    ->where('status', VetorMlKnowledgeOutbox::PENDING)->orderByDesc('id')->first();
                if ($latest === null) {
                    continue;
                }
                $stats['superseded'] += VetorMlKnowledgeOutbox::query()->where('document_key', $key)
                    ->where('status', VetorMlKnowledgeOutbox::PENDING)->where('id', '<', $latest->id)
                    ->update(['status' => VetorMlKnowledgeOutbox::SUPERSEDED, 'processed_at' => now()]);
                if ($latest->available_at->isFuture()) {
                    continue; // aguardando a próxima tentativa
                }
                $stats[$this->deliver($latest)]++;
            }
        } finally {
            $lock->release();
        }

        return $stats;
    }

    /** Resultado: sent, deduplicated, superseded, retry ou failed. */
    private function deliver(VetorMlKnowledgeOutbox $event, ?int $version = null, bool $rebased = false): string
    {
        $state = VetorMlKnowledgeDocument::query()->firstOrCreate(
            ['document_key' => $event->document_key],
            ['source' => $event->source, 'status' => 'pending'],
        );
        $version ??= max($event->id, (int) $state->synced_version + 1);

        try {
            $response = $event->operation === 'delete' ? $this->sendDelete($event, $state, $version) : $this->sendUpsert($event, $version);
        } catch (ConnectionException) {
            return $this->retry($event, $state, 'unavailable');
        } catch (RequestException $exception) { // consulta do id remoto na exclusão
            return $this->retry($event, $state, 'http_'.$exception->response->status());
        }

        if ($response === null) { // exclusão de algo que nunca chegou ao VetorML
            return $this->settle($event, $state, 'sent', ['status' => 'deleted', 'remote_document_id' => null, 'synced_hash' => null], $version);
        }

        $status = $response->status();
        Log::info('vetorml.knowledge.sync', ['key' => $event->document_key, 'operation' => $event->operation, 'event' => $event->id, 'http' => $status]);

        if ($status === 409 && $response->json('code') === 'stale_source_version') {
            $applied = (int) $response->json('source_version');
            if (! $rebased && $applied >= $version && $this->isLatest($event)) {
                // O MySQL é a fonte oficial: se este ainda é o evento mais recente do documento, a versão remota
                // maior veio de antes de um restore. Reenvia uma única vez acima dela.
                Log::warning('vetorml.knowledge.rebase', ['key' => $event->document_key, 'event' => $event->id, 'applied' => $applied]);

                return $this->deliver($event, $applied + 1, rebased: true);
            }
            $event->update(['status' => VetorMlKnowledgeOutbox::SUPERSEDED, 'error' => 'stale_source_version', 'processed_at' => now()]);

            return 'superseded';
        }
        if ($event->operation === 'delete' && $status === 404) {
            return $this->settle($event, $state, 'sent', ['status' => 'deleted', 'remote_document_id' => null, 'synced_hash' => null], $version);
        }
        if ($response->successful()) {
            if ($event->operation === 'delete') {
                return $this->settle($event, $state, 'sent', ['status' => 'deleted', 'remote_document_id' => null, 'synced_hash' => null], $version);
            }

            return $this->settle($event, $state, $response->json('deduplicated') ? 'deduplicated' : 'sent', [
                'status' => 'synced',
                'remote_document_id' => (int) $response->json('document.id'),
                'synced_hash' => $event->payload_hash,
            ], $version);
        }
        if ($status === 429 || $status >= 500) {
            return $this->retry($event, $state, 'http_'.$status, (int) $response->header('Retry-After'));
        }

        // 401/403/404/422: configuração ou contrato; sem retentativa automática (use --retry-failed).
        $event->update(['status' => VetorMlKnowledgeOutbox::FAILED, 'error' => 'http_'.$status, 'processed_at' => now()]);
        $state->update(['status' => 'failed', 'failures' => $state->failures + 1, 'last_error' => 'http_'.$status]);

        return 'failed';
    }

    private function sendUpsert(VetorMlKnowledgeOutbox $event, int $version): Response
    {
        $payload = json_decode((string) $event->payload, true, 32, JSON_THROW_ON_ERROR);
        $metadata = array_intersect_key($payload, array_flip(['application', 'document', 'topic', 'module', 'language', 'visibility', 'keywords']))
            + ['payload_hash' => $event->payload_hash];

        return $this->client()
            ->attach('file', (string) $event->payload, ($payload['topic'] ?? 'documento').'.json', ['Content-Type' => 'application/json'])
            ->post('/v1/knowledge/documents', [
                'knowledge_base_id' => (string) config('services.vetorml_knowledge.base_id'),
                'external_id' => $event->document_key,
                'source_version' => (string) $version,
                'format' => 'json',
                'title' => mb_substr((string) ($payload['title'] ?? ''), 0, 300),
                'source' => self::document(),
                'source_uri' => isset($payload['topic']) ? ManualTopicPayload::url((string) $payload['topic']) : null,
                'metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);
    }

    private function sendDelete(VetorMlKnowledgeOutbox $event, VetorMlKnowledgeDocument $state, int $version): ?Response
    {
        $remoteId = $state->remote_document_id ?? $this->findRemoteId($event->document_key);
        if ($remoteId === null) {
            return null;
        }

        return $this->client()->delete('/v1/knowledge/documents/'.$remoteId.'?source_version='.$version);
    }

    private function findRemoteId(string $key): ?int
    {
        foreach ($this->remoteDocuments($key) as $document) {
            if ($document['external_id'] === $key) {
                return (int) $document['id'];
            }
        }

        return null;
    }

    /**
     * Documentos ativos da base no VetorML (sem conteúdo), para reconciliação.
     *
     * @return list<array<string, mixed>>
     */
    public function remoteDocuments(?string $prefix = null): array
    {
        $items = [];
        $after = 0;
        do {
            $response = $this->client()->get('/v1/knowledge/documents', array_filter([
                'knowledge_base_id' => config('services.vetorml_knowledge.base_id'),
                'external_id_prefix' => $prefix,
                'after_id' => $after,
                'limit' => 500,
            ], fn ($value) => $value !== null))->throw();
            array_push($items, ...$response->json('items'));
            $after = $response->json('next_after_id');
        } while ($after !== null);

        return $items;
    }

    private function isLatest(VetorMlKnowledgeOutbox $event): bool
    {
        return ! VetorMlKnowledgeOutbox::query()->where('document_key', $event->document_key)->where('id', '>', $event->id)->exists();
    }

    /** @param array<string, mixed> $state */
    private function settle(VetorMlKnowledgeOutbox $event, VetorMlKnowledgeDocument $doc, string $result, array $state, int $version): string
    {
        $event->update(['status' => VetorMlKnowledgeOutbox::DONE, 'error' => null, 'processed_at' => now()]);
        $doc->update($state + ['synced_version' => $version, 'failures' => 0, 'last_error' => null, 'last_synced_at' => now()]);

        return $result;
    }

    private function retry(VetorMlKnowledgeOutbox $event, VetorMlKnowledgeDocument $state, string $error, int $retryAfter = 0): string
    {
        $attempts = $event->attempts + 1;
        $state->update(['failures' => $state->failures + 1, 'last_error' => $error]);
        Log::warning('vetorml.knowledge.retry', ['key' => $event->document_key, 'event' => $event->id, 'attempt' => $attempts, 'error' => $error]);

        if ($attempts >= (int) config('services.vetorml_knowledge.max_attempts', 12)) {
            $event->update(['status' => VetorMlKnowledgeOutbox::FAILED, 'attempts' => $attempts, 'error' => $error, 'processed_at' => now()]);
            $state->update(['status' => 'failed']);

            return 'failed';
        }

        $delay = max($retryAfter, min(3600, 30 * 2 ** ($attempts - 1)));
        $event->update(['attempts' => $attempts, 'error' => $error, 'available_at' => now()->addSeconds($delay)]);

        return 'retry';
    }

    public function configured(): bool
    {
        return filled(config('services.vetorml_knowledge.url'))
            && filled(config('services.vetorml_knowledge.base_id'))
            && filled(config('services.vetorml_knowledge.document'))
            && $this->token() !== null;
    }

    private function token(): ?string
    {
        $file = config('services.vetorml_knowledge.token_file');
        if (filled($file)) {
            $token = @file_get_contents((string) $file, length: 512);

            return $token !== false && filled(trim($token)) ? trim($token) : null;
        }

        $token = config('services.vetorml_knowledge.token');

        return filled($token) ? (string) $token : null;
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl((string) config('services.vetorml_knowledge.url'))
            ->withToken((string) $this->token())
            ->acceptJson()
            ->withoutRedirecting()
            ->connectTimeout(2)
            ->timeout((int) config('services.vetorml_knowledge.timeout', 10))
            ->withHeaders(['X-Tenant-ID' => (string) config('services.vetorml_knowledge.tenant')]);
    }
}
