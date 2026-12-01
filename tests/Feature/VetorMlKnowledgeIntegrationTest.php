<?php

use App\Models\Admin\HelpTopic;
use App\Models\HelpAssistantAnswer;
use App\Models\VetorMlKnowledgeDocument;
use App\Models\VetorMlKnowledgeOutbox;
use App\Services\VetorMl\KnowledgeSync;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
 * VETORML-13 — integração real com um VetorML descartável (API + worker + PostgreSQL/pgvector + modelo).
 * Só roda com VETORML_IT_URL definido (gateway/vetorml/scripts/platform-sync-it.sh); nunca em produção.
 */
beforeEach(function () {
    if (! filled(env('VETORML_IT_URL'))) {
        $this->markTestSkipped('Integração VetorML desligada (VETORML_IT_URL).');
    }
    $this->withoutVite();
    Queue::fake(); // o envio é feito pelo comando, como o agendador faz
    config([
        'services.vetorml_knowledge.enabled' => true,
        'services.vetorml_knowledge.url' => env('VETORML_IT_URL'),
        'services.vetorml_knowledge.token' => env('VETORML_IT_SYNC_TOKEN'),
        'services.vetorml_knowledge.base_id' => (int) env('VETORML_IT_BASE_ID'),
        'services.vetorml_assistant.enabled' => true,
        'services.vetorml_assistant.url' => env('VETORML_IT_URL'),
        'services.vetorml_assistant.token' => env('VETORML_IT_READ_TOKEN'),
        'services.vetorml_assistant.base_id' => (int) env('VETORML_IT_BASE_ID'),
        'services.vetorml_assistant.cache_seconds' => 0,
    ]);
});

/** Espera o worker indexar todos os documentos ativos da base. */
function itWaitIndexed(int $expected): array
{
    $sync = app(KnowledgeSync::class);
    for ($i = 0; $i < 180; $i++) {
        $docs = $sync->remoteDocuments();
        if (count($docs) === $expected && collect($docs)->every(fn ($d) => $d['status'] === 'ready')) {
            return $docs;
        }
        usleep(500_000);
    }

    throw new RuntimeException('indexação não terminou');
}

test('manual import, edits, bulk removal, restore, outage and assistant against a real VetorML', function () {
    $root = App\Models\User::factory()->create(['tenant_id' => null, 'user_number' => null, 'roles' => App\Models\User::ROLE_ROOT_SYSTEM]);
    $orphan = HelpTopic::query()->create(['slug' => 'topico-orfao', 'title' => 'Tópico órfão', 'content' => '<p>Conteúdo que sai do manual.</p>', 'category' => null, 'position' => 99]);
    $this->artisan('vetorml:knowledge-sync --publish')->assertSuccessful();
    itWaitIndexed(1);

    // 1) importação do manual: cria os tópicos e remove o órfão modelo a modelo (evento de exclusão)
    $this->actingAs($root)->post(route('admin.help-topics.import'))->assertRedirect();
    $count = HelpTopic::query()->count();
    expect(HelpTopic::query()->whereKey($orphan->id)->exists())->toBeFalse();
    $this->artisan('vetorml:knowledge-sync --publish')->assertSuccessful();
    $docs = itWaitIndexed($count);
    expect(collect($docs)->pluck('external_id')->unique())->toHaveCount($count)
        ->and(collect($docs)->pluck('external_id'))->not->toContain(KnowledgeSync::topicKey('topico-orfao'));

    // 2) reimportação idempotente
    $before = VetorMlKnowledgeOutbox::query()->count();
    $this->post(route('admin.help-topics.import'))->assertRedirect();
    expect(VetorMlKnowledgeOutbox::query()->count())->toBe($before);

    // 3) edição de um tópico: só ele ganha versão nova
    $topic = HelpTopic::query()->where('slug', 'orcamentos')->firstOrFail();
    $topic->update(['content' => $topic->content.'<p>Observação nova da integração.</p>']);
    $this->artisan('vetorml:knowledge-sync --publish')->assertSuccessful();
    $after = collect(itWaitIndexed($count))->keyBy('external_id');
    $byKey = collect($docs)->keyBy('external_id');
    $changed = $after->filter(fn ($d, $k) => $d['latest_version'] !== $byKey[$k]['latest_version'])->keys()->all();
    expect($changed)->toBe([KnowledgeSync::topicKey('orcamentos')]);

    // 4) restauração de backup do MySQL: estado e outbox voltam ao passado; a edição seguinte ainda chega
    VetorMlKnowledgeOutbox::query()->delete();
    VetorMlKnowledgeDocument::query()->delete();
    $topic->refresh()->update(['title' => $topic->title.' (restaurado)']);
    $this->artisan('vetorml:knowledge-sync --publish')->assertSuccessful();
    $state = VetorMlKnowledgeDocument::query()->where('document_key', KnowledgeSync::topicKey('orcamentos'))->firstOrFail();
    expect($state->status)->toBe('synced')->and($state->synced_version)->toBeGreaterThan($after[KnowledgeSync::topicKey('orcamentos')]['source_version']);
    $this->artisan('vetorml:knowledge-sync --full --dry-run')->assertSuccessful();
    $this->artisan('vetorml:knowledge-sync --full --reconcile')->assertSuccessful();
    itWaitIndexed($count);

    // 5) indisponibilidade: o evento fica pendente e é enviado quando o VetorML volta
    config(['services.vetorml_knowledge.url' => 'http://127.0.0.1:9']);
    $topic->refresh()->update(['title' => 'Orçamentos']);
    $this->artisan('vetorml:knowledge-sync --publish');
    expect(VetorMlKnowledgeOutbox::query()->where('status', 'pending')->count())->toBe(1);
    config(['services.vetorml_knowledge.url' => env('VETORML_IT_URL')]);
    VetorMlKnowledgeOutbox::query()->update(['available_at' => now()->subSecond()]);
    $this->artisan('vetorml:knowledge-sync --publish')->assertSuccessful();
    expect(VetorMlKnowledgeOutbox::query()->where('status', 'pending')->count())->toBe(0);
    itWaitIndexed($count);

    // 6) assistente real: resposta do tópico local, nada da base de outra aplicação
    $user = App\Models\User::factory()->create();
    $this->actingAs($user)->getJson(route('app.help-assistant.status'))->assertJson(['available' => true]);
    $answer = $this->postJson(route('app.help-assistant.ask'), ['question' => 'Como fazer um orçamento?'])->assertOk()->json();
    expect($answer['outcome'])->toBe('answered')->and($answer['topic']['slug'])->toBe('orcamentos');
    $secret = $this->postJson(route('app.help-assistant.ask'), ['question' => 'Qual é a senha do cofre da filial?'])->json();
    expect($secret['outcome'])->toBe('no_evidence')
        ->and(HelpAssistantAnswer::query()->pluck('query_sha256')->every(fn ($h) => strlen($h) === 64))->toBeTrue();

    // 7) a credencial de sincronização não lê nem escreve na base de outra aplicação
    $other = Http::baseUrl(env('VETORML_IT_URL'))->withToken(env('VETORML_IT_SYNC_TOKEN'))->withHeaders(['X-Tenant-ID' => 'platform'])
        ->get('/v1/knowledge/documents', ['knowledge_base_id' => (int) env('VETORML_IT_OTHER_BASE_ID')]);
    expect($other->status())->toBe(404);
    $search = Http::baseUrl(env('VETORML_IT_URL'))->withToken(env('VETORML_IT_READ_TOKEN'))->withHeaders(['X-Tenant-ID' => 'platform'])
        ->post('/v1/knowledge/search', ['query' => 'senha do cofre da filial', 'include_below_threshold' => true])->json();
    expect(collect($search['results'])->pluck('knowledge_base_id')->unique()->all())->toBe([(int) env('VETORML_IT_BASE_ID')]);

    // 8) revogação: credencial de leitura desativada deixa o assistente indisponível, sem afetar a ajuda comum
    config(['services.vetorml_assistant.token' => 'token-revogado']);
    $this->postJson(route('app.help-assistant.ask'), ['question' => 'Como fazer um orçamento? outra vez'])->assertOk()->assertJsonPath('outcome', 'unavailable');
    $this->getJson(route('app.help-topics.index'))->assertOk();
});
