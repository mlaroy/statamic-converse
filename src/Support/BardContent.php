<?php

namespace Cascadia\StatamicConverse\Support;

use Illuminate\Support\Str;
use Statamic\Facades\Markdown;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Bard\Augmentor;

/**
 * Pro: Bard content for the content tools.
 *
 * The model writes Markdown. It becomes HTML through Statamic's Markdown
 * parser with raw HTML stripped and unsafe links dropped, then Bard's value
 * through Statamic's own HTML-to-ProseMirror conversion (the one Bard uses
 * for HTML content). Anything the field's toolbar doesn't offer (a heading
 * level, a table, an image...) is refused by name.
 *
 * It also turns Bard values back into readable text for approval cards and
 * the change log.
 */
class BardContent
{
    /** Node and mark types, and the toolbar button that allows each. */
    protected const BUTTONS = [
        'bulletList' => ['unorderedlist', 'bulletlist'],
        'orderedList' => ['orderedlist'],
        'blockquote' => ['quote'],
        'codeBlock' => ['codeblock'],
        'horizontalRule' => ['horizontalrule'],
        'table' => ['table'],
        'image' => ['image'],
        'bold' => ['bold'],
        'italic' => ['italic'],
        'strike' => ['strikethrough'],
        'underline' => ['underline'],
        'code' => ['code'],
        'link' => ['anchor', 'link'],
        'superscript' => ['superscript'],
        'subscript' => ['subscript'],
        'small' => ['small'],
    ];

    protected const NAMES = [
        'bulletList' => 'bulleted lists', 'orderedList' => 'numbered lists', 'blockquote' => 'quotes',
        'codeBlock' => 'code blocks', 'horizontalRule' => 'horizontal lines', 'table' => 'tables',
        'image' => 'images', 'bold' => 'bold text', 'italic' => 'italics', 'strike' => 'strikethrough',
        'underline' => 'underlines', 'code' => 'inline code', 'link' => 'links', 'superscript' => 'superscript',
        'subscript' => 'subscript', 'small' => 'small text',
    ];

    /** Always fine: the bones of any text. */
    protected const ALWAYS = ['doc', 'paragraph', 'text', 'hardBreak', 'listItem', 'tableRow', 'tableCell', 'tableHeader'];

    /**
     * Markdown to Bard nodes, or why not.
     *
     * @return array{0: list<array<string, mixed>>, 1: ?string}
     */
    public static function fromMarkdown(Field $field, string $markdown): array
    {
        $html = Markdown::parser('default')
            ->newInstance(['html_input' => 'strip', 'allow_unsafe_links' => false])
            ->parse($markdown);

        $nodes = (new Augmentor($field->fieldtype()))->renderHtmlToProsemirror($html)['content'] ?? [];

        $notAllowed = static::notAllowed($nodes, static::buttons($field));

        if ($notAllowed !== []) {
            return [[], "\"{$field->display()}\" doesn't offer ".static::list($notAllowed).' in its toolbar, so leave those out.'];
        }

        return [array_values($nodes), null];
    }

    /**
     * @return list<string>
     */
    public static function buttons(Field $field): array
    {
        $buttons = $field->get('buttons');

        return is_array($buttons) ? array_values($buttons) : ['h2', 'h3', 'bold', 'italic', 'unorderedlist', 'orderedlist', 'removeformat', 'quote', 'anchor', 'image', 'table'];
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  list<string>  $buttons
     * @return list<string> Friendly names of what isn't allowed.
     */
    public static function notAllowed(array $nodes, array $buttons): array
    {
        $found = [];

        $walk = function (array $nodes) use (&$walk, &$found, $buttons) {
            foreach ($nodes as $node) {
                if (! is_array($node)) {
                    continue;
                }

                $type = (string) ($node['type'] ?? '');

                if ($type === 'heading') {
                    $level = (int) ($node['attrs']['level'] ?? 1);

                    if (! in_array("h{$level}", $buttons, true)) {
                        $found["h{$level}"] = "level {$level} headings";
                    }
                } elseif ($type === 'set') {
                    $found['set'] = 'sets';
                } elseif (! in_array($type, self::ALWAYS, true) && ! array_intersect(self::BUTTONS[$type] ?? ["__{$type}"], $buttons)) {
                    $found[$type] = self::NAMES[$type] ?? $type;
                }

                foreach ((array) ($node['marks'] ?? []) as $mark) {
                    $mark = (string) ($mark['type'] ?? '');

                    if (! array_intersect(self::BUTTONS[$mark] ?? ["__{$mark}"], $buttons)) {
                        $found[$mark] = self::NAMES[$mark] ?? $mark;
                    }
                }

                $walk((array) ($node['content'] ?? []));
            }
        };

        $walk($nodes);

        return array_values($found);
    }

    /**
     * Whether a stored Bard value has sets (custom blocks).
     */
    public static function hasSets(mixed $value): bool
    {
        return is_array($value) && collect($value)->contains(fn ($node) => is_array($node) && ($node['type'] ?? null) === 'set');
    }

    /**
     * Whether a value looks like Bard's ProseMirror nodes.
     */
    public static function looksLikeBard(mixed $value): bool
    {
        return is_array($value) && $value !== [] && array_is_list($value)
            && collect($value)->every(fn ($node) => is_array($node) && is_string($node['type'] ?? null));
    }

    /**
     * Readable text: paragraphs, "## " headings, "- " list items, and
     * "[set: type]" for sets. Inline marks are dropped.
     *
     * @param  array<int, mixed>|string|null  $value
     */
    public static function toText(array|string|null $value): string
    {
        if (is_string($value)) {
            return trim(html_entity_decode(strip_tags(preg_replace('/<\/(p|h[1-6]|li|blockquote)>/i', "\n\n", $value))));
        }

        $blocks = [];

        foreach ((array) $value as $node) {
            $blocks[] = static::block($node);
        }

        return trim(implode("\n\n", array_filter($blocks, fn ($block) => $block !== '')));
    }

    /**
     * For an approval card: "3 paragraphs: “The first 200 characters…”".
     */
    public static function summary(array|string|null $value, int $length = 200): string
    {
        $text = static::toText($value);

        if ($text === '') {
            return '(empty)';
        }

        $count = is_array($value) ? count($value) : substr_count($text, "\n\n") + 1;

        return $count.' '.Str::plural('block', $count).': "'.Str::limit(preg_replace('/\s+/', ' ', $text), $length, '…').'"';
    }

    protected static function block(mixed $node, string $prefix = ''): string
    {
        if (! is_array($node)) {
            return '';
        }

        return match ($node['type'] ?? '') {
            'heading' => str_repeat('#', (int) ($node['attrs']['level'] ?? 2)).' '.static::inline($node),
            'bulletList', 'orderedList' => collect($node['content'] ?? [])
                ->map(fn ($item, $i) => (($node['type'] === 'orderedList') ? ($i + 1).'. ' : '- ').trim(collect($item['content'] ?? [])->map(fn ($child) => static::block($child))->implode(' ')))
                ->implode("\n"),
            'blockquote' => '> '.collect($node['content'] ?? [])->map(fn ($child) => static::block($child))->implode(' '),
            'set' => '[set: '.($node['attrs']['values']['type'] ?? 'block').']',
            'horizontalRule' => '---',
            'image' => '[image]',
            default => static::inline($node),
        };
    }

    protected static function inline(array $node): string
    {
        if (($node['type'] ?? null) === 'text') {
            return (string) ($node['text'] ?? '');
        }

        if (($node['type'] ?? null) === 'hardBreak') {
            return "\n";
        }

        return collect($node['content'] ?? [])->map(fn ($child) => is_array($child) ? static::inline($child) : '')->implode('');
    }

    /**
     * @param  list<string>  $items
     */
    protected static function list(array $items): string
    {
        return count($items) > 1 ? implode(', ', array_slice($items, 0, -1)).' or '.end($items) : $items[0];
    }
}
