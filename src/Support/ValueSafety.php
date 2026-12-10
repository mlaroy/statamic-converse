<?php

namespace Cascadia\StatamicConverse\Support;

use Illuminate\Support\Str;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Extension\CommonMark\Node\Block\HtmlBlock;
use League\CommonMark\Extension\CommonMark\Node\Block\IndentedCode;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Extension\Table\Table;
use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Node\Block\Document;
use League\CommonMark\Parser\MarkdownParser;
use League\CommonMark\Util\RegexHelper;
use Statamic\Facades\Markdown;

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
     * text stays). Real code (code spans, fenced and indented code blocks)
     * is left as written.
     *
     * What counts as code, and whether anything unsafe is left, is decided
     * by league/commonmark, the parser Statamic renders Markdown with, so a
     * look-alike (an escaped backtick, "~~~" in the middle of a line) can't
     * hide HTML from the cleanup. The result is parsed again after each
     * pass; if HTML or an unsafe link would still render, the next pass
     * also cleans inside code spans, and as a last resort every "<" and "["
     * outside code blocks becomes plain text.
     */
    public static function markdown(string $markdown): string
    {
        if (config('statamic-converse.markdown_html', false)) {
            return $markdown;
        }

        $clean = $markdown;

        for ($pass = 0; $pass < 6; $pass++) {
            // Later passes stop trusting code spans: removing a tag can make
            // new ones out of the text around it.
            $clean = static::cleanMarkdown($clean, keepCodeSpans: $pass < 3);

            if (! static::markdownIsUnsafe($clean)) {
                return $clean;
            }
        }

        return static::escapeMarkdown($clean);
    }

    /**
     * Whether this Markdown would render any raw HTML, or a link or image
     * with an unsafe address.
     */
    public static function markdownIsUnsafe(string $markdown): bool
    {
        $walker = static::parseMarkdown($markdown)->walker();

        while ($event = $walker->next()) {
            $node = $event->getNode();

            if (! $event->isEntering()) {
                continue;
            }

            if ($node instanceof HtmlInline || $node instanceof HtmlBlock) {
                return true;
            }

            if (($node instanceof Link || $node instanceof Image) && ! static::isSafeUrl($node->getUrl())) {
                return true;
            }
        }

        return false;
    }

    protected static function parseMarkdown(string $markdown): Document
    {
        return (new MarkdownParser(Markdown::parser('default')->environment()))->parse($markdown);
    }

    /**
     * One cleanup pass. The parser says which lines are code blocks (left
     * alone), raw HTML blocks (no code spans in there) and other blocks,
     * so a code span is only looked for inside one block, as CommonMark does.
     */
    protected static function cleanMarkdown(string $markdown, bool $keepCodeSpans): string
    {
        [$lines, $code, $chunks] = static::markdownLines($markdown);

        $out = '';
        $line = 1;
        $count = count($lines);

        while ($line <= $count) {
            if (isset($code[$line])) {
                $out .= $lines[$line++];

                continue;
            }

            [$end, $html] = $chunks[$line] ?? [$line, false];
            $end = min($end, $count);
            $text = '';

            for ($i = $line; $i <= $end; $i++) {
                if (isset($code[$i])) {
                    $end = $i - 1;

                    break;
                }

                $text .= $lines[$i];
            }

            $end = max($end, $line);
            $out .= static::cleanInline($text, $keepCodeSpans && ! $html);
            $line = $end + 1;
        }

        return $out;
    }

    /**
     * The document's lines (1-based, each with its line ending), the lines
     * that belong to code blocks, and where each other block starts and
     * ends ([start => [end, is raw HTML]]).
     *
     * @return array{0: array<int, string>, 1: array<int, true>, 2: array<int, array{0: int, 1: bool}>}
     */
    protected static function markdownLines(string $markdown): array
    {
        // Split the way league/commonmark counts lines.
        $parts = preg_split('/(\r\n|\n|\r)/', $markdown, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$markdown];
        $lines = [];

        for ($i = 0; $i < count($parts); $i += 2) {
            $lines[count($lines) + 1] = $parts[$i].($parts[$i + 1] ?? '');
        }

        $code = [];
        $chunks = [];
        $walker = static::parseMarkdown($markdown)->walker();

        while ($event = $walker->next()) {
            $node = $event->getNode();

            if (! $event->isEntering() || ! $node instanceof AbstractBlock || $node instanceof Document) {
                continue;
            }

            $start = (int) $node->getStartLine();
            $end = max($start, (int) $node->getEndLine());

            if ($start < 1) {
                continue; // table sections, rows and cells: handled with their table
            }

            if ($node instanceof FencedCode || $node instanceof IndentedCode) {
                for ($i = $start; $i <= $end; $i++) {
                    $code[$i] = true;
                }

                continue;
            }

            if ($node instanceof Table) {
                // A code span never runs from one row into the next.
                for ($i = $start; $i <= $end; $i++) {
                    $chunks[$i] = [$i, false];
                }

                continue;
            }

            $leaf = true;

            foreach ($node->children() as $child) {
                if ($child instanceof AbstractBlock) {
                    $leaf = false;

                    break;
                }
            }

            if ($leaf && ! $node->parent() instanceof Table && ! isset($chunks[$start])) {
                $chunks[$start] = [$end, $node instanceof HtmlBlock];
            }
        }

        return [$lines, $code, $chunks];
    }

    /**
     * Cleans one block's text, leaving real code spans as they are.
     */
    protected static function cleanInline(string $text, bool $keepCodeSpans): string
    {
        $out = '';

        foreach ($keepCodeSpans ? static::splitCodeSpans($text) : [[$text, false]] as [$part, $isCode]) {
            $out .= $isCode ? $part : static::cleanText($part);
        }

        return $out;
    }

    /**
     * Splits inline Markdown into code spans and everything else, by
     * CommonMark's rules: a backslash-escaped backtick opens nothing, a
     * run of backticks closes only on a run of the same length, and an HTML
     * tag or autolink that starts first wins over a code span.
     *
     * @return list<array{0: string, 1: bool}>
     */
    protected static function splitCodeSpans(string $text): array
    {
        $parts = [];
        $buffer = '';
        $length = strlen($text);
        $i = 0;

        while ($i < $length) {
            $char = $text[$i];

            if ($char === '\\' && $i + 1 < $length && ctype_punct($text[$i + 1])) {
                $buffer .= substr($text, $i, 2);
                $i += 2;

                continue;
            }

            if ($char === '<' && ($html = static::htmlAt($text, $i)) !== null) {
                $buffer .= $html;
                $i += strlen($html);

                continue;
            }

            if ($char === '`') {
                $run = strspn($text, '`', $i);
                $close = null;
                $from = $i + $run;

                while (($found = strpos($text, '`', $from)) !== false) {
                    $closing = strspn($text, '`', $found);

                    if ($closing === $run) {
                        $close = $found;

                        break;
                    }

                    $from = $found + $closing;
                }

                if ($close === null) {
                    $buffer .= str_repeat('`', $run);
                    $i += $run;

                    continue;
                }

                $parts[] = [$buffer, false];
                $parts[] = [substr($text, $i, $close + $run - $i), true];
                $buffer = '';
                $i = $close + $run;

                continue;
            }

            $buffer .= $char;
            $i++;
        }

        $parts[] = [$buffer, false];

        return $parts;
    }

    /**
     * The raw HTML or autolink starting at this "<", as CommonMark reads it.
     */
    protected static function htmlAt(string $text, int $at): ?string
    {
        if (preg_match('/\G(?:'.RegexHelper::PARTIAL_OPENTAG.'|'.RegexHelper::PARTIAL_CLOSETAG.')/', $text, $match, 0, $at)
            || preg_match('/\G<[A-Za-z][A-Za-z0-9.+-]{1,31}:[^<>\x00-\x20]*>/', $text, $match, 0, $at)
            || preg_match('/\G<[^<>\s@]+@[^<>\s]+>/', $text, $match, 0, $at)) {
            return $match[0];
        }

        foreach (['<!--' => '-->', '<?' => '?>', '<![CDATA[' => ']]>', '<!' => '>'] as $opener => $terminator) {
            if (substr_compare($text, $opener, $at, strlen($opener)) === 0) {
                $end = strpos($text, $terminator, $at + strlen($opener));

                return $end === false ? null : substr($text, $at, $end + strlen($terminator) - $at);
            }
        }

        return null;
    }

    /**
     * Raw HTML and unsafe link addresses out of text that isn't code.
     */
    protected static function cleanText(string $part): string
    {
        // Autolinks: <https://example.com> stays when safe.
        $part = preg_replace_callback('/<([a-z][a-z0-9+.-]*:[^<>\s]*)>/i', fn ($m) => static::isSafeUrl($m[1]) ? $m[0] : '', $part);
        // HTML comments and tags (but not the autolinks kept above).
        $part = preg_replace('/<!--.*?-->/s', '', $part);
        $part = preg_replace('/<\s*\/?\s*(?:[a-z][a-z0-9-]*(?:\s[^>]*)?\/?|![^>]*|\?[^>]*)>/i', '', $part);
        // Inline links and images: [text](address "title"). The text may hold
        // balanced brackets ([a [b]](...)), as CommonMark allows.
        $part = preg_replace_callback('/(!?(\[(?:[^\[\]]++|(?2))*\]))\(\s*<?([^)\s>]*)>?((?:\s+"[^"]*")?)\s*\)/', fn ($m) => static::isSafeUrl($m[3]) ? $m[0] : $m[1].'()', $part);

        // Reference definitions: [id]: address
        return preg_replace_callback('/^(\s{0,3}\[[^\]]+\]:\s*)<?(\S+?)>?(\s.*)?$/m', fn ($m) => static::isSafeUrl($m[2]) ? $m[0] : '', $part);
    }

    /**
     * Last resort: every "<" and "[" outside code blocks as a character
     * reference, which CommonMark never reads as markup, so no HTML, link
     * or image can be left. Only reached for input built to slip past the
     * passes above.
     */
    protected static function escapeMarkdown(string $markdown): string
    {
        [$lines, $code] = static::markdownLines($markdown);

        foreach ($lines as $number => $line) {
            if (! isset($code[$number])) {
                $lines[$number] = str_replace(['<', '['], ['&lt;', '&#91;'], $line);
            }
        }

        return implode('', $lines);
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
