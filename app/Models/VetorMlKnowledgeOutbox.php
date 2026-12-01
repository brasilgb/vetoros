<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Evento persistente da sincronização do manual com o VetorML (VETORML-13, contrato knowledge-sync).
 * O id do evento é a source_version enviada (nunca abaixo da última aplicada).
 *
 * @property int $id
 * @property string $source
 * @property string $document_key
 * @property string $operation
 * @property string|null $payload
 * @property string|null $payload_hash
 * @property string $status
 * @property int $attempts
 * @property Carbon $available_at
 * @property string|null $error
 * @property Carbon|null $processed_at
 */
class VetorMlKnowledgeOutbox extends Model
{
    public const PENDING = 'pending';

    public const DONE = 'done';

    public const SUPERSEDED = 'superseded';

    public const FAILED = 'failed';

    public const UPDATED_AT = null;

    protected $table = 'vetorml_knowledge_outbox';

    protected $fillable = ['source', 'document_key', 'operation', 'payload', 'payload_hash', 'status', 'attempts', 'available_at', 'error', 'processed_at'];

    protected function casts(): array
    {
        return ['available_at' => 'datetime', 'processed_at' => 'datetime', 'attempts' => 'integer'];
    }
}
