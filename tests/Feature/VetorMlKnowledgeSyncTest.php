<?php

use App\Models\Admin\HelpTopic;
use App\Models\User;
use App\Models\VetorMlKnowledgeDocument;
use App\Models\VetorMlKnowledgeOutbox;
use App\Services\VetorMl\KnowledgeSync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/* VETORML-13: sincronização do manual com o VetorML (outbox, versões, exclusão em massa, restore, dry-run). */

beforeEach(function () {
    $this->withoutVite();
    Queue::fake();
    $GLOBALS['vml13_faked'] = false;
    config([
        'services.vetorml_knowledge.enabled' => true,
        'services.vetorml_knowledge.url' => 'http://vetorml.test',
        'services.vetorml_knowledge.token' => 'sync-token',
        'services.vetorml_knowledge.base_id' => '7',
    ]);
});

function vml13Root(): User
{
    return User::factory()->create(['tenant_id' => null, 'user_number' => null, 'roles' => User::ROLE_ROOT_SYSTEM]);
}

function vml13Topic(string $slug, string $title = 'Tópico'): HelpTopic
{
    return HelpTopic::query()->create(['slug' => $slug, 'title' => $title, 'content' => '<p>Resumo.</p><h3>Passo a passo</h3><ul><li>Primeiro</li></ul>', 'category' => null, 'position' => 0]);
}

/**
 * VetorML falso (um único Http::fake por teste; as respostas mudam pelo estado): GET lista sem itens, DELETE 200,
 * POST com a fila de respostas ou com a resposta padrão.
 *
 * @param  list<array{0: int, 1: array<string, mixed>}>  $queue
 */
function vml13Fake(int $docId = 41, int $postStatus = 202, bool $dedup = false, array $queue = []): void
{
    $GLOBALS['vml13_post'] = [$postStatus, $postStatus >= 400 ? [] : ['document' => ['id' => $docId], 'deduplicated' => $dedup]];
    $GLOBALS['vml13_queue'] = $queue;
    if (! empty($GLOBALS['vml13_faked'])) {
        return;
    }
    $GLOBALS['vml13_faked'] = true;
    Http::fake(function (Request $r) {
        if ($r->method() === 'GET') {
            return Http::response(['items' => [], 'next_after_id' => null]);
        }
        if ($r->method() === 'DELETE') {
            return Http::response(['ok' => true]);
        }
        [$status, $body] = array_shift($GLOBALS['vml13_queue']) ?? $GLOBALS['vml13_post'];

        return Http::response($body, $status);
    });
}

function vml13Version(Request $r): ?string
{
    $field = collect($r->data())->firstWhere('name', 'source_version');

    return $field['contents'] ?? null;
}

test('importing the manual records one event per topic and removes leftovers model by model', function () {
    $orphan = vml13Topic('topico-antigo', 'Tópico removido do manual');
    VetorMlKnowledgeOutbox::query()->delete();

    $this->actingAs(vml13Root())->post(route('admin.help-topics.import'))->assertRedirect(route('admin.help-topics.index'));

    $count = 34;
    expect(HelpTopic::query()->count())->toBe($count)
        ->and(HelpTopic::query()->whereKey($orphan->id)->exists())->toBeFalse()
        ->and(VetorMlKnowledgeOutbox::query()->where('operation', 'upsert')->count())->toBe($count)
        ->and(VetorMlKnowledgeOutbox::query()->where('operation', 'delete')->pluck('document_key')->all())
        ->toBe([KnowledgeSync::topicKey('topico-antigo')]);

    $payload = json_decode((string) VetorMlKnowledgeOutbox::query()->where('operation', 'upsert')->value('payload'), true);
    expect($payload['schema'])->toBe('vetor-knowledge-topic/1')
        ->and($payload['application'])->toBe('vetoros')
        ->and($payload['document'])->toBe('vetoros-manual')
        ->and($payload['content'])->not->toMatch('/<[a-z][^>]*>/i');

    // reimportação idempotente: nada muda, nenhum evento novo
    $before = VetorMlKnowledgeOutbox::query()->count();
    $this->post(route('admin.help-topics.import'))->assertRedirect();
    expect(VetorMlKnowledgeOutbox::query()->count())->toBe($before);
});

test('saving a topic without a real content change records nothing', function () {
    $topic = vml13Topic('estavel');
    $topic->touch();
    $topic->update(['title' => 'Tópico']);
    expect(VetorMlKnowledgeOutbox::query()->where('document_key', KnowledgeSync::topicKey('estavel'))->count())->toBe(1);
});

test('nothing is recorded while the integration is disabled', function () {
    config(['services.vetorml_knowledge.enabled' => false]);
    vml13Topic('desligado');
    expect(VetorMlKnowledgeOutbox::query()->count())->toBe(0);
});

test('edits, renames and deletions become ordered events and only the newest is delivered', function () {
    $topic = vml13Topic('inicio', 'Início');
    $topic->update(['title' => 'Início rápido']);
    $topic->update(['slug' => 'comeco']);

    vml13Fake(41);
    $stats = app(KnowledgeSync::class)->publishDue();

    // "inicio": 2 upserts superados + exclusão enviada (sem id remoto conhecido: nada a apagar)
    expect($stats['superseded'])->toBe(2)
        ->and(VetorMlKnowledgeDocument::query()->where('document_key', KnowledgeSync::topicKey('comeco'))->value('remote_document_id'))->toBe(41)
        ->and(VetorMlKnowledgeDocument::query()->where('document_key', KnowledgeSync::topicKey('inicio'))->value('status'))->toBe('deleted');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && str_contains($r->body(), 'manual:vetoros-manual:comeco'));

    vml13Fake(41);
    HelpTopic::query()->where('slug', 'comeco')->first()->delete();
    app(KnowledgeSync::class)->publishDue();
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/v1/knowledge/documents/41?source_version='));
    expect(VetorMlKnowledgeDocument::query()->where('document_key', KnowledgeSync::topicKey('comeco'))->value('status'))->toBe('deleted');
});

test('after a database restore the version is rebased above the applied one', function () {
    $topic = vml13Topic('restaurado');
    // estado de antes do restore: o VetorML já aplicou a versão 500
    VetorMlKnowledgeDocument::query()->where('document_key', KnowledgeSync::topicKey('restaurado'))->update(['synced_version' => 500]);
    vml13Fake(9);
    app(KnowledgeSync::class)->publishDue();
    Http::assertSent(fn (Request $r) => $r->method() === 'POST' && vml13Version($r) === '501');

    // estado perdido também (restore completo): 409 no evento mais recente gera um único reenvio acima da remota
    VetorMlKnowledgeDocument::query()->delete();
    $topic->update(['title' => 'Restaurado de novo']);
    vml13Fake(9, queue: [[409, ['code' => 'stale_source_version', 'source_version' => 900]]]);
    $stats = app(KnowledgeSync::class)->publishDue();
    expect($stats['sent'])->toBe(1)
        ->and(VetorMlKnowledgeDocument::query()->where('document_key', KnowledgeSync::topicKey('restaurado'))->value('synced_version'))->toBe(901);
});

test('unavailability is retried with backoff and contract errors fail until retried', function () {
    vml13Topic('falha');
    vml13Fake(postStatus: 503);
    expect(app(KnowledgeSync::class)->publishDue()['retry'])->toBe(1);
    $event = VetorMlKnowledgeOutbox::query()->latest('id')->first();
    expect($event->status)->toBe('pending')->and($event->available_at->isFuture())->toBeTrue();

    $event->update(['available_at' => now()->subSecond()]);
    vml13Fake(postStatus: 401);
    expect(app(KnowledgeSync::class)->publishDue()['failed'])->toBe(1);

    vml13Fake(3, 200, true);
    $this->artisan('vetorml:knowledge-sync --retry-failed')->assertSuccessful();
    expect(VetorMlKnowledgeDocument::query()->where('document_key', KnowledgeSync::topicKey('falha'))->value('status'))->toBe('synced');
});

test('full sync has a dry run and also removes documents without a local topic', function () {
    vml13Topic('um');
    vml13Topic('dois');
    VetorMlKnowledgeOutbox::query()->delete();
    VetorMlKnowledgeDocument::query()->create(['document_key' => KnowledgeSync::topicKey('sumiu'), 'source' => 'help_topic', 'status' => 'synced', 'remote_document_id' => 77]);

    $this->artisan('vetorml:knowledge-sync --full --dry-run')
        ->expectsOutputToContain('2 tópico(s) seriam enviados e 1 exclusão(ões)')
        ->assertSuccessful();
    expect(VetorMlKnowledgeOutbox::query()->count())->toBe(0);

    vml13Fake(5, 200, true);
    $this->artisan('vetorml:knowledge-sync --full')->assertSuccessful();
    expect(VetorMlKnowledgeOutbox::query()->where('status', 'done')->count())->toBe(3)
        ->and(VetorMlKnowledgeDocument::query()->where('document_key', KnowledgeSync::topicKey('sumiu'))->value('status'))->toBe('deleted');
    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_contains($r->url(), '/documents/77?source_version='));
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer sync-token') && $r->hasHeader('X-Tenant-ID', 'platform'));
});
