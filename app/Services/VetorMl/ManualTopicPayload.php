<?php

namespace App\Services\VetorMl;

use App\Models\Admin\HelpTopic;

/**
 * Formato do tópico do manual do VetorOS no contrato vetor-knowledge-topic/1 (VETORML-13).
 *
 * O manual do VetorOS guarda HTML (gerado por vetoros:export-manual). Para o VetorML o conteúdo vai em Markdown:
 * títulos viram "## seção" (subseções dos fragmentos) e itens de lista viram "- item". O HTML é confiável (só o
 * RootAdmin importa), mas nenhuma marcação segue adiante.
 */
final class ManualTopicPayload
{
    /** Campos do tópico que mudam o conteúdo enviado. */
    public const FIELDS = ['slug', 'title', 'content', 'category', 'position'];

    /** Tópicos sugeridos quando o assistente se abstém. */
    public const SUGGESTED = ['configuracao-inicial', 'botoes', 'suporte'];

    public static function url(string $slug): string
    {
        return '/app/ajuda/'.$slug;
    }

    /** @return array<string, mixed> */
    public static function for(HelpTopic $topic): array
    {
        return [
            'schema' => 'vetor-knowledge-topic/1',
            'application' => (string) config('services.vetorml_knowledge.application'),
            'document' => KnowledgeSync::document(),
            'topic' => $topic->slug,
            'module' => $topic->category,
            'language' => (string) config('services.vetorml_knowledge.language', 'pt-BR'),
            'visibility' => 'product',
            'title' => $topic->title,
            'keywords' => [],
            'position' => (int) $topic->position,
            'content' => self::markdown($topic),
        ];
    }

    public static function markdown(HelpTopic $topic): string
    {
        return self::fromHtml((string) $topic->content);
    }

    public static function fromHtml(string $html): string
    {
        $text = (string) preg_replace('/\s+/u', ' ', $html);
        $text = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#isu', ' ', $text);
        $text = (string) preg_replace_callback('#<h[1-6]\b[^>]*>(.*?)</h[1-6]>#isu', fn (array $m) => "\n\n## ".trim(strip_tags($m[1]))."\n\n", $text);
        $text = (string) preg_replace('#<li\b[^>]*>#iu', "\n- ", $text);
        $text = (string) preg_replace('#<br\s*/?>#iu', "\n", $text);
        $text = (string) preg_replace('#</(p|div|ul|ol|table|tr|section|blockquote|li)>#iu', "\n", $text);
        $text = (string) preg_replace('#<(td|th)\b[^>]*>#iu', ' | ', $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(fn (string $line) => trim((string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $line)), explode("\n", $text));
        $lines = array_values(array_filter($lines, fn (string $line) => $line !== '' && $line !== '-'));

        // Linha em branco antes de cada título para o Markdown continuar legível.
        $out = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, '## ') && $out !== []) {
                $out[] = '';
            }
            $out[] = $line;
        }

        return trim(implode("\n", $out));
    }
}
