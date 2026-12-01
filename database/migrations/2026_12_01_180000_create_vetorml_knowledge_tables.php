<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * VETORML-13: sincronização do manual com o VetorML (Transactional Outbox) e registro do assistente.
 * O evento nasce na mesma transação da alteração do tópico; o id do evento é a source_version.
 * help_assistant_answers guarda só hash e tamanho da pergunta, nunca o texto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vetorml_knowledge_outbox', function (Blueprint $table): void {
            $table->id();
            $table->string('source', 40);
            $table->string('document_key', 191);
            $table->string('operation', 10);
            $table->longText('payload')->nullable();
            $table->char('payload_hash', 64)->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('available_at')->useCurrent();
            $table->string('error', 120)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['status', 'available_at']);
            $table->index(['document_key', 'id']);
        });

        Schema::create('vetorml_knowledge_documents', function (Blueprint $table): void {
            $table->id();
            $table->string('document_key', 191)->unique();
            $table->string('source', 40);
            $table->unsignedBigInteger('remote_document_id')->nullable();
            $table->unsignedBigInteger('synced_version')->nullable();
            $table->char('synced_hash', 64)->nullable();
            $table->string('status', 20);
            $table->unsignedInteger('failures')->default(0);
            $table->string('last_error', 120)->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
            $table->index('status');
        });

        Schema::create('help_assistant_answers', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('tenant_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->char('query_sha256', 64);
            $table->unsignedSmallInteger('query_chars');
            $table->string('page', 120)->nullable();
            $table->string('outcome', 20);
            $table->string('topic_slug', 120)->nullable();
            $table->unsignedInteger('latency_ms')->default(0);
            $table->boolean('helpful')->nullable();
            $table->timestamp('rated_at')->nullable();
            $table->timestamps();
            $table->index(['outcome', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('help_assistant_answers');
        Schema::dropIfExists('vetorml_knowledge_documents');
        Schema::dropIfExists('vetorml_knowledge_outbox');
    }
};
