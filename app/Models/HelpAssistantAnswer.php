<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Registro de uma pergunta ao assistente (VETORML-13). Guarda só hash e tamanho da pergunta, nunca o texto.
 *
 * @property int $id
 * @property string $uuid
 * @property int|null $tenant_id
 * @property int $user_id
 * @property string $outcome
 * @property string|null $topic_slug
 * @property bool|null $helpful
 */
class HelpAssistantAnswer extends Model
{
    protected $fillable = ['uuid', 'tenant_id', 'user_id', 'query_sha256', 'query_chars', 'page', 'outcome', 'topic_slug', 'latency_ms', 'helpful', 'rated_at'];

    protected function casts(): array
    {
        return ['helpful' => 'boolean', 'rated_at' => 'datetime', 'latency_ms' => 'integer', 'query_chars' => 'integer'];
    }
}
