<?php

use App\Models\Admin\HelpTopic;
use App\Models\HelpAssistantAnswer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\VetorMl\KnowledgeSync;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/* VETORML-13: assistente do manual (extrativo, desligado por padrão, falha isolada, cache e privacidade). */

beforeEach(function () {
    $this->withoutVite();
    Queue::fake();
    config([
        'services.vetorml_knowledge.enabled' => false,
        'services.vetorml_assistant.enabled' => true,
        'services.vetorml_assistant.url' => 'http://vetorml.test',
        'services.vetorml_assistant.token' => 'read-token',
        'services.vetorml_assistant.base_id' => '8',
        'services.vetorml_assistant.tenants' => '',
    ]);
    HelpTopic::query()->create(['slug' => 'ordens', 'title' => 'Ordens de serviço', 'category' => null, 'position' => 1, 'content' => '<p>A ordem de serviço registra o atendimento.</p><h3>5.1 Abrir uma OS</h3><p>Use quando o equipamento chega.</p><ul><li>Clique em Nova OS.</li><li>Informe o defeito.</li></ul>']);
    HelpTopic::query()->create(['slug' => 'suporte', 'title' => 'Suporte', 'category' => null, 'position' => 2, 'content' => '<p>Fale com o suporte.</p>']);
});

function vml13User(): User
{
    return User::factory()->create();
}

function vml13BlockedUser(): User
{
    $tenant = Tenant::factory()->create(['expires_at' => now()->subDays(40), 'subscription_status' => 'blocked']);

    return User::factory()->forTenant($tenant->id)->create();
}

/** @return array<string, mixed> */
function vml13Hit(string $external, string $section = '5.1 Abrir uma OS'): array
{
    return ['chunk_id' => 1, 'content' => '- Passo que veio do VetorML.', 'knowledge_base_id' => 8, 'evidence' => true,
        'source' => ['external_id' => $external, 'section' => 'Ordens de serviço › '.$section, 'title' => 'x']];
}

test('the assistant is off by default and the regular help keeps working', function () {
    config(['services.vetorml_assistant.enabled' => false]);
    $user = vml13User();
    Http::fake();
    $this->actingAs($user)->getJson(route('app.help-assistant.status'))->assertOk()->assertJson(['available' => false]);
    $this->postJson(route('app.help-assistant.ask'), ['question' => 'como faço isso?'])->assertOk()->assertJson(['outcome' => 'unavailable']);
    $this->getJson(route('app.help-topics.index'))->assertOk();
    Http::assertNothingSent();
});

test('answers come from the local topic section where the evidence was found', function () {
    Http::fake(['vetorml.test/*' => Http::response(['results' => [
        vml13Hit('manual:outra-aplicacao-manual:ordens'),     // outra origem: descartada
        vml13Hit(KnowledgeSync::topicKey('inexistente')),       // tópico que não existe localmente: descartado
        vml13Hit(KnowledgeSync::topicKey('ordens')),
        ['evidence' => false, 'source' => ['external_id' => KnowledgeSync::topicKey('suporte')]],
    ]])]);
    $user = vml13User();

    $this->actingAs($user)->postJson(route('app.help-assistant.ask'), ['question' => 'como abro uma ordem de serviço?', 'page' => '/app/dashboard'])
        ->assertOk()
        ->assertJsonPath('outcome', 'answered')
        ->assertJsonPath('topic.slug', 'ordens')
        ->assertJsonPath('section', '5.1 Abrir uma OS')
        ->assertJsonPath('steps.0', 'Clique em Nova OS.')
        ->assertJsonCount(0, 'related');

    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer read-token') && $r->hasHeader('X-Tenant-ID', 'platform')
        && $r['knowledge_base_ids'] === [8] && $r['mode'] === 'hybrid');
    $row = HelpAssistantAnswer::query()->sole();
    expect($row->query_sha256)->toBe(hash('sha256', mb_strtolower('como abro uma ordem de serviço?')))
        ->and($row->outcome)->toBe('answered')
        ->and(json_encode($row->getAttributes()))->not->toContain('como abro uma ordem de serviço?');
});

test('no evidence abstains with suggestions and failures become unavailable', function () {
    $user = vml13User();
    $mode = 200;
    Http::fake(function () use (&$mode) {
        if ($mode === 0) {
            throw new ConnectionException('down');
        }

        return Http::response($mode === 200 ? ['results' => []] : [], $mode);
    });
    $this->actingAs($user)->postJson(route('app.help-assistant.ask'), ['question' => 'como controlo a frota de caminhões?'])
        ->assertOk()->assertJsonPath('outcome', 'no_evidence')->assertJsonCount(1, 'suggestions');

    foreach ([500, 401] as $mode) {
        $this->postJson(route('app.help-assistant.ask'), ['question' => "pergunta que falha {$mode}?"])
            ->assertOk()->assertJsonPath('outcome', 'unavailable');
    }
    $mode = 0;
    $this->postJson(route('app.help-assistant.ask'), ['question' => 'pergunta sem conexão?'])->assertOk()->assertJsonPath('outcome', 'unavailable');
});

test('answers are cached per question and invalidated when the manual changes', function () {
    $user = vml13User();
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;

        return Http::response(['results' => [vml13Hit(KnowledgeSync::topicKey('ordens'))]]);
    });
    $this->actingAs($user);
    $this->postJson(route('app.help-assistant.ask'), ['question' => 'como abro uma ordem de serviço?'])->assertOk();
    $this->postJson(route('app.help-assistant.ask'), ['question' => 'como abro uma ordem de serviço?'])->assertOk();
    expect($calls)->toBe(1);

    $this->travel(2)->seconds();
    HelpTopic::query()->where('slug', 'ordens')->first()->update(['title' => 'Título revisado']);
    $this->postJson(route('app.help-assistant.ask'), ['question' => 'como abro uma ordem de serviço?'])->assertOk()->assertJsonPath('topic.title', 'Título revisado');
    expect($calls)->toBe(2);
});

test('gradual release by tenant and feedback limited to the author', function () {
    $user = vml13User();
    $other = vml13User();
    config(['services.vetorml_assistant.tenants' => '999999']);
    $this->actingAs($user)->getJson(route('app.help-assistant.status'))->assertJson(['available' => false]);

    config(['services.vetorml_assistant.tenants' => (string) $user->tenant_id]);
    $this->getJson(route('app.help-assistant.status'))->assertJson(['available' => true]);

    Http::fake(['vetorml.test/*' => Http::response(['results' => []])]);
    $id = $this->postJson(route('app.help-assistant.ask'), ['question' => 'onde vejo isso?'])->json('id');
    $this->actingAs($other)->postJson(route('app.help-assistant.feedback'), ['id' => $id, 'helpful' => true])->assertNotFound();
    $this->actingAs($user)->postJson(route('app.help-assistant.feedback'), ['id' => $id, 'helpful' => false])->assertOk();
    expect(HelpAssistantAnswer::query()->where('uuid', $id)->value('helpful'))->toBeFalse();

    $this->postJson(route('app.help-assistant.ask'), ['question' => 'x'])->assertUnprocessable();
});

test('assistant routes require login and an active tenant', function () {
    $this->getJson(route('app.help-assistant.status'))->assertUnauthorized();
    $this->postJson(route('app.help-assistant.ask'), ['question' => 'como faço?'])->assertUnauthorized();

    $blocked = vml13BlockedUser();
    $response = $this->actingAs($blocked)->getJson(route('app.help-assistant.status'));
    expect($response->status())->not->toBe(200);
});
