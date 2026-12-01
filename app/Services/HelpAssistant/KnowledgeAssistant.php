<?php

namespace App\Services\HelpAssistant;

use App\Models\Admin\HelpTopic;
use App\Models\HelpAssistantAnswer;
use App\Models\User;
use App\Services\VetorMl\KnowledgeSync;
use App\Services\VetorMl\ManualTopicPayload;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Assistente de conhecimento do manual (VETORML-13), no mesmo contrato do VetorLeads (VETORML-12).
 *
 * Extrativo: a recuperação é a busca híbrida do VetorML na base do manual; a resposta é montada com o texto do
 * próprio tópico local, a partir da seção onde a evidência foi encontrada. Não usa IA generativa. Só tópicos que
 * existem localmente viram resposta; qualquer outra origem é descartada. Sem evidência, abstém-se.
 * Indisponibilidade do VetorML vira outcome=unavailable e nunca afeta outra operação.
 *
 * O VetorML fornece o conhecimento; a aplicação controla interface, permissões (rotas do grupo "app"),
 * disponibilidade (flag e lista opcional de tenants), formatação e avaliação.
 */
class KnowledgeAssistant
{
    public const ANSWERED = 'answered';

    public const NO_EVIDENCE = 'no_evidence';

    public const UNAVAILABLE = 'unavailable';

    public static function configured(): bool
    {
        return (bool) config('services.vetorml_assistant.enabled')
            && filled(config('services.vetorml_assistant.url'))
            && filled(config('services.vetorml_assistant.base_id'))
            && self::token() !== null;
    }

    /** Liberação gradual: lista vazia = todos os tenants que passam pelas rotas do sistema. */
    public function availableFor(?int $tenantId): bool
    {
        if (! self::configured()) {
            return false;
        }
        $allowed = array_filter(array_map('trim', explode(',', (string) config('services.vetorml_assistant.tenants', ''))));

        return $allowed === [] || ($tenantId !== null && in_array((string) $tenantId, $allowed, true));
    }

    /** @return array<string, mixed> */
    public function ask(User $user, string $question, ?string $page = null): array
    {
        $started = hrtime(true);
        $tenantId = $user->tenant_id !== null ? (int) $user->tenant_id : null;
        $question = Str::of($question)->squish()->limit(300, '')->toString();
        $topics = HelpTopic::query()->orderBy('position')->get()->keyBy('slug');

        if (! $this->availableFor($tenantId)) {
            $result = ['outcome' => self::UNAVAILABLE];
        } else {
            $hits = $this->search($question, $topics);
            $result = $hits === null ? ['outcome' => self::UNAVAILABLE] : $this->compose($hits, $topics);
        }

        $answer = HelpAssistantAnswer::query()->create([
            'uuid' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'user_id' => $user->id,
            'query_sha256' => hash('sha256', mb_strtolower($question)),
            'query_chars' => mb_strlen($question),
            'page' => $page !== null ? mb_substr($page, 0, 120) : null,
            'outcome' => $result['outcome'],
            'topic_slug' => $result['topic']['slug'] ?? null,
            'latency_ms' => (int) ((hrtime(true) - $started) / 1_000_000),
        ]);

        return ['id' => $answer->uuid] + $result
            + ['suggestions' => $result['outcome'] === self::ANSWERED ? [] : $this->suggestions($topics)];
    }

    /**
     * Fragmentos com evidência devolvidos pelo VetorML, cacheados por pergunta e revisão do manual (qualquer
     * importação muda a revisão e invalida o cache). null = VetorML indisponível ou recusou a chamada.
     *
     * @param  Collection<string, HelpTopic>  $topics
     * @return list<array<string, mixed>>|null
     */
    private function search(string $question, Collection $topics): ?array
    {
        $revision = $topics->count().'|'.$topics->max('updated_at');
        $key = 'help-assistant:'.hash('sha256', mb_strtolower($question).'|'.$revision.'|'.config('services.vetorml_assistant.base_id'));
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return array_values($cached);
        }

        try {
            $response = Http::baseUrl((string) config('services.vetorml_assistant.url'))
                ->withToken((string) self::token())
                ->acceptJson()->withoutRedirecting()
                ->connectTimeout(2)->timeout(max(1, (int) config('services.vetorml_assistant.timeout', 4)))
                ->withHeaders(['X-Tenant-ID' => (string) config('services.vetorml_assistant.tenant')])
                ->post('/v1/knowledge/search', [
                    'query' => $question,
                    'knowledge_base_ids' => [(int) config('services.vetorml_assistant.base_id')],
                    'top_k' => 5,
                    'mode' => 'hybrid',
                ]);
        } catch (ConnectionException) {
            Log::warning('vetorml.assistant.unavailable', ['error' => 'connection']);

            return null;
        }

        if (! $response->successful() || ! is_array($response->json('results'))) {
            Log::warning('vetorml.assistant.unavailable', ['http' => $response->status()]);

            return null;
        }

        $hits = array_values(array_filter($response->json('results'), fn ($hit) => is_array($hit) && ($hit['evidence'] ?? false) === true));
        Cache::put($key, $hits, max(0, (int) config('services.vetorml_assistant.cache_seconds', 600)));

        return $hits;
    }

    /**
     * @param  list<array<string, mixed>>  $hits
     * @param  Collection<string, HelpTopic>  $topics
     * @return array<string, mixed>
     */
    private function compose(array $hits, Collection $topics): array
    {
        $prefix = KnowledgeSync::topicKey('');
        $matched = [];
        foreach ($hits as $hit) {
            $external = (string) ($hit['source']['external_id'] ?? '');
            $slug = str_starts_with($external, $prefix) ? substr($external, strlen($prefix)) : null;
            if ($slug !== null && $topics->has($slug) && ! isset($matched[$slug])) {
                $matched[$slug] = $hit;
            }
        }
        if ($matched === []) {
            return ['outcome' => self::NO_EVIDENCE];
        }

        $slug = array_key_first($matched);
        $topic = $topics[$slug];
        $hit = $matched[$slug];
        $sections = $this->sections(ManualTopicPayload::markdown($topic));
        $wanted = $this->fold($this->sectionLabel($hit['source']['section'] ?? null) ?? '');
        $section = collect($sections)->first(fn (array $s) => $wanted !== '' && $this->fold($s['title']) === $wanted)
            ?? collect($sections)->first(fn (array $s) => $s['items'] !== [])
            ?? $sections[0] ?? ['title' => '', 'paragraphs' => [], 'items' => []];
        $intro = collect($sections)->firstWhere('title', '') ?? $section;

        return [
            'outcome' => self::ANSWERED,
            'topic' => ['slug' => $topic->slug, 'title' => $topic->title, 'category' => $topic->getAttribute('category')],
            'summary' => $intro['paragraphs'][0] ?? $section['paragraphs'][0] ?? null,
            'section' => $section['title'] !== '' ? $section['title'] : null,
            'details' => array_slice($section['paragraphs'], $section === $intro ? 1 : 0, 3),
            'steps' => array_slice($section['items'], 0, 12),
            'evidence' => [
                'section' => $this->sectionLabel($hit['source']['section'] ?? null),
                'excerpt' => Str::limit($this->plain((string) preg_replace('/(^|\s)[-*•]\s+/u', '$1', (string) ($hit['content'] ?? ''))), 320),
            ],
            'related' => collect(array_slice(array_keys($matched), 1, 2))
                ->map(fn (string $other) => ['slug' => $other, 'title' => $topics[$other]->title])->all(),
        ];
    }

    /**
     * Seções "## Título" do Markdown do tópico: parágrafos e itens de lista em texto puro.
     *
     * @return list<array{title: string, paragraphs: list<string>, items: list<string>}>
     */
    private function sections(string $markdown): array
    {
        $sections = [['title' => '', 'paragraphs' => [], 'items' => []]];
        foreach (preg_split('/\R/u', $markdown) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^#{1,6}\s+(.+)$/u', $line, $match)) {
                $sections[] = ['title' => $this->plain($match[1]), 'paragraphs' => [], 'items' => []];

                continue;
            }
            $current = array_key_last($sections);
            if (preg_match('/^(?:[-*]|\d+[.)])\s+(.+)$/u', $line, $match)) {
                $sections[$current]['items'][] = $this->plain($match[1]);
            } else {
                $sections[$current]['paragraphs'][] = $this->plain($line);
            }
        }

        return array_values(array_filter($sections, fn (array $s) => $s['paragraphs'] !== [] || $s['items'] !== [] || $s['title'] !== ''));
    }

    private function sectionLabel(mixed $section): ?string
    {
        if (! is_string($section) || $section === '') {
            return null;
        }

        return Str::of($section)->afterLast('›')->trim()->limit(80)->toString();
    }

    private function fold(string $text): string
    {
        return Str::of($text)->ascii()->lower()->squish()->toString();
    }

    private function plain(string $text): string
    {
        $text = strip_tags($text);
        $text = (string) preg_replace(['/\*\*(.+?)\*\*/u', '/`([^`]*)`/u', '/\[([^\]]+)\]\([^)]*\)/u', '/^#+\s*/mu', '/^>\s*/mu'], ['$1', '$1', '$1', '', ''], $text);

        return trim(html_entity_decode(Str::squish($text), ENT_QUOTES | ENT_HTML5));
    }

    /**
     * @param  Collection<string, HelpTopic>  $topics
     * @return list<array{slug: string, title: string}>
     */
    private function suggestions(Collection $topics): array
    {
        return collect(ManualTopicPayload::SUGGESTED)->filter(fn (string $slug) => $topics->has($slug))->take(3)
            ->map(fn (string $slug) => ['slug' => $slug, 'title' => $topics[$slug]->title])->values()->all();
    }

    private static function token(): ?string
    {
        $file = config('services.vetorml_assistant.token_file');
        if (filled($file)) {
            $token = @file_get_contents((string) $file, length: 512);

            return $token !== false && filled(trim($token)) ? trim($token) : null;
        }
        $token = config('services.vetorml_assistant.token');

        return filled($token) ? (string) $token : null;
    }
}
