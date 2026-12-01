<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Estado da sincronização de um tópico do manual no VetorML (sem conteúdo).
 *
 * @property int $id
 * @property string $document_key
 * @property string $source
 * @property int|null $remote_document_id
 * @property int|null $synced_version
 * @property string|null $synced_hash
 * @property string $status
 * @property int $failures
 * @property string|null $last_error
 * @property Carbon|null $last_synced_at
 */
class VetorMlKnowledgeDocument extends Model
{
    protected $table = 'vetorml_knowledge_documents';

    protected $fillable = ['document_key', 'source', 'remote_document_id', 'synced_version', 'synced_hash', 'status', 'failures', 'last_error', 'last_synced_at'];

    protected function casts(): array
    {
        return ['last_synced_at' => 'datetime', 'remote_document_id' => 'integer', 'synced_version' => 'integer', 'failures' => 'integer'];
    }
}
