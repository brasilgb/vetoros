<?php

namespace App\Models\Admin;

use App\Services\VetorMl\KnowledgeSync;
use Illuminate\Database\Eloquent\Model;

class HelpTopic extends Model
{
    protected $fillable = [
        'slug',
        'title',
        'content',
        'category',
        'position',
    ];

    protected static function booted(): void
    {
        // VETORML-13: o evento da outbox é gravado na mesma transação da alteração do tópico.
        static::saved(fn (HelpTopic $topic) => app(KnowledgeSync::class)->recordHelpTopic($topic));
        static::deleted(fn (HelpTopic $topic) => app(KnowledgeSync::class)->recordHelpTopic($topic, deleted: true));
    }
}
