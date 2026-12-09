<?php

namespace Cascadia\StatamicConverse\Support;

use Illuminate\Support\Str;

/**
 * Pro: keeps text from the model honest on approval cards and safe in
 * storage.
 *
 * - Markdown fields get the same treatment as Bard: raw HTML is stripped and
 *   links with unsafe addresses (javascript:, data: and the like) lose their
 *   address, unless the site allows raw HTML (statamic-converse.markdown_html).
 * - Text and textarea values are saved as written, since many sites output
 *   them escaped, but the card says when they contain HTML, scripts, event
 *   attributes or links, so the person approving can see it.
 * - Bard links and images keep only safe addresses.
 */
class ValueSafety
{
    /** Address schemes a link or image may use. Relative links and #anchors are fine too. */
    public const SAFE_SCHEMES = ['http', 'https', 'mailto', 'tel', 'statamic'];

    protected const LINK_PATTERN = '/(?:\b(?:https?|ftp|file|javascript|vbscript|data|mailto|tel|sms|statamic):|\bwww\.)[^\s<>"\'`)\]]*/i';

    public static function isSafeUrl(?string $url): bool
    {
        // Browsers ignore control characters and spaces inside a scheme.
        $url = preg_replace('/[\x00-\x20]+/', '', html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5));

        if ($url === '' || str_starts_with($url, '#') || str_starts_with($url, '/') || str_starts_with($url, '?') || str_starts_with($url, '.')) {
            return ! str_starts_with($url, '//') || static::isSafeUrl('https:'.$url);
        }

        if (! preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $match)) {
            return true; // relative, like "about" or "page.html"
        }

        return in_array(strtolower($match[1]), self::SAFE_SCHEMES, true);
    }

    /**
     * What an approval card should point out about a text value: HTML,
     * scripts, event attributes, encoded characters, and every link.
     *
     * @return list<string>
     */
    public static function warnings(mixed $value): array
    {
        if (! is_string($value) || $value === '') {
            return [];
        }

        $warnings = [];

        if (preg_match('/<\s*script\b/i', $value)) {
            $warnings[] = 'contains a script';
        } elseif (preg_match('/<\s*\/?\s*[a-z!][^>]*>/i', $value)) {
            $warnings[] = 'contains HTML';
        }

        if (preg_match('/\bon[a-z]+\s*=/i', $value) && str_contains($value, '<')) {
            $warnings[] = 'contains event attributes (like onclick)';
        }

        if (preg_match('/&#x?[0-9a-f]+;?/i', $value)) {
            $warnings[] = 'contains encoded characters';
        }

        $links = static::links($value);
        $unsafe = array_values(array_filter($links, fn (string $link) => ! static::isSafeUrl($link)));

        if ($unsafe !== []) {
            $warnings[] = 'contains unsafe links: '.static::listOf($unsafe);
        }

        $safe = array_values(array_diff($links, $unsafe));

        if ($safe !== []) {
            $warnings[] = 'contains links: '.static::listOf($safe);
        }

        return $warnings;
    }

    /**
     * Every address in a text: bare URLs, scheme links, Markdown link and
     * image targets, and href/src attributes.
     *
     * @return list<string>
     */
    public static function links(string $value): array
    {
        $found = [];

        if (preg_match_all('/\]\(\s*<?([^)\s>]+)/', $value, $matches)) {
            array_push($found, ...$matches[1]);
        }

        if (preg_match_all('/^\s{0,3}\[[^\]]+\]:\s*<?(\S+?)>?(?:\s|$)/m', $value, $matches)) {
            array_push($found, ...$matches[1]);
        }

        if (preg_match_all('/\b(?:href|src|action|formaction|xlink:href)\s*=\s*(["\']?)([^"\'\s>]+)\1/i', $value, $matches)) {
            array_push($found, ...$matches[2]);
        }

        if (preg_match_all(self::LINK_PATTERN, $value, $matches)) {
            array_push($found, ...$matches[0]);
        }

        $found = array_map(fn (string $link) => rtrim($link, '.,;:!?'), $found);

        return array_values(array_unique(array_filter($found, fn (string $link) => $link !== '')));
    }

    /**
     * Markdown with raw HTML removed and unsafe link addresses dropped (the
     * text stays). Code spans and fenced code are left as written.
     */
    public static function markdown(string $markdown): string
    {
        if (config('statamic-converse.markdown_html', false)) {
            return $markdown;
        }

        $parts = preg_split('/(```.*?```|~~~.*?~~~|`[^`\n]*`)/s', $markdown, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$markdown];

        foreach ($parts as $index => $part) {
            if ($index % 2 === 1) {
                continue; // code
            }

            // Autolinks: <https://example.com> stays when safe.
            $part = preg_replace_callback('/<([a-z][a-z0-9+.-]*:[^<>\s]*)>/i', fn ($m) => static::isSafeUrl($m[1]) ? $m[0] : '', $part);
            // HTML comments and tags (but not the autolinks kept above).
            $part = preg_replace('/<!--.*?-->/s', '', $part);
            $part = preg_replace('/<\s*\/?\s*(?:[a-z][a-z0-9-]*(?:\s[^>]*)?\/?|![^>]*|\?[^>]*)>/i', '', $part);
            // Inline links and images: [text](address "title")
            $part = preg_replace_callback('/(!?\[[^\]]*\])\(\s*<?([^)\s>]*)>?((?:\s+"[^"]*")?)\s*\)/', fn ($m) => static::isSafeUrl($m[2]) ? $m[0] : $m[1].'()', $part);
            // Reference definitions: [id]: address
            $part = preg_replace_callback('/^(\s{0,3}\[[^\]]+\]:\s*)<?(\S+?)>?(\s.*)?$/m', fn ($m) => static::isSafeUrl($m[2]) ? $m[0] : '', $part);

            $parts[$index] = $part;
        }

        return implode('', $parts);
    }

    /**
     * Bard nodes with unsafe link marks removed (the text stays) and images
     * with unsafe addresses dropped.
     *
     * @param  array<int, mixed>  $nodes
     * @return array<int, mixed>
     */
    public static function bard(array $nodes): array
    {
        $clean = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                $clean[] = $node;

                continue;
            }

            if (($node['type'] ?? null) === 'image' && ! static::isSafeUrl($node['attrs']['src'] ?? '')) {
                continue;
            }

            if (isset($node['marks']) && is_array($node['marks'])) {
                $node['marks'] = array_values(array_filter($node['marks'], fn ($mark) => ! is_array($mark) || ($mark['type'] ?? null) !== 'link' || static::isSafeUrl($mark['attrs']['href'] ?? '')));

                if ($node['marks'] === []) {
                    unset($node['marks']);
                }
            }

            if (isset($node['content']) && is_array($node['content'])) {
                $node['content'] = static::bard($node['content']);
            }

            $clean[] = $node;
        }

        return $clean;
    }

    /**
     * Link and image addresses in Bard nodes (sets skipped).
     *
     * @param  array<int, mixed>|string|null  $nodes
     * @return list<string>
     */
    public static function bardLinks(array|string|null $nodes): array
    {
        if (is_string($nodes)) {
            return static::links($nodes);
        }

        $found = [];

        $walk = function (array $nodes) use (&$walk, &$found) {
            foreach ($nodes as $node) {
                if (! is_array($node) || ($node['type'] ?? null) === 'set') {
                    continue;
                }

                if (($node['type'] ?? null) === 'image' && filled($node['attrs']['src'] ?? null)) {
                    $found[] = (string) $node['attrs']['src'];
                }

                foreach ((array) ($node['marks'] ?? []) as $mark) {
                    if (is_array($mark) && ($mark['type'] ?? null) === 'link' && filled($mark['attrs']['href'] ?? null)) {
                        $found[] = (string) $mark['attrs']['href'];
                    }
                }

                $walk((array) ($node['content'] ?? []));
            }
        };

        $walk((array) $nodes);

        return array_values(array_unique($found));
    }

    /**
     * A text value for a card: whole up to $limit characters, then
     * "(+N more characters)", with any warnings first so they're never cut.
     */
    public static function shown(string $text, int $limit): string
    {
        $warnings = static::warnings($text);
        $flat = preg_replace('/\s+/', ' ', $text);
        $length = mb_strlen($flat);
        $shown = $length > $limit
            ? mb_substr($flat, 0, $limit).'… (+'.($length - $limit).' more characters)'
            : $flat;

        return ($warnings !== [] ? '(Check this: it '.implode('; it ', $warnings).') ' : '').$shown;
    }

    /**
     * @param  list<string>  $items
     */
    public static function listOf(array $items, int $max = 5): string
    {
        $items = array_map(fn ($item) => Str::limit($item, 80, '…'), $items);

        return implode(', ', array_slice($items, 0, $max)).(count($items) > $max ? ' and '.(count($items) - $max).' more' : '');
    }
}
