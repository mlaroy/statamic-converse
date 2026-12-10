<?php

namespace Cascadia\StatamicConverse\Support;

use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Cascadia\StatamicConverse\Tools\WriteTool;
use Illuminate\Container\Container;
use Illuminate\Support\Str;
use Laravel\Converse\ApprovalTool;
use Statamic\Facades\Entry;
use Throwable;

/**
 * What people see of a tool's arguments under an approval's reason, on
 * chat app cards (Slack, Teams, Telegram) and in the control panel's
 * Details (statamic-converse.card_arguments):
 *
 * - "none" (default): nothing for the add-on's own write tools, whose
 *   reason already says exactly what will change, entry by entry;
 * - "readable": a short version, with entries by title and slug instead of
 *   ids;
 * - "raw": the tool's arguments as Converse shows them.
 *
 * Tools that don't extend WriteTool always show their arguments as they
 * are, since their reason may not say everything. Only the card changes:
 * what runs, and what was approved, stay the same.
 */
class CardArguments
{
    public static function for(ApprovalTool $tool): ApprovalTool
    {
        $mode = (string) config('statamic-converse.card_arguments', 'none');

        if ($mode === 'raw' || ! static::describesItself($tool->name())) {
            return $tool;
        }

        return new ApprovalTool($tool->id(), $tool->name(), $mode === 'readable' ? static::readable($tool->arguments()) : [], $tool->reason());
    }

    /**
     * Whether the tool is one of the add-on's write tools (their reason
     * describes the whole change).
     */
    public static function describesItself(string $name): bool
    {
        return in_array($name, static::ownTools(), true);
    }

    /**
     * The names of the add-on's write tools (and tool packs' WriteTools).
     *
     * @return list<string>
     */
    public static function ownTools(): array
    {
        try {
            return collect(Container::getInstance()->make(ToolRegistry::class)->classes())
                ->filter(fn ($class) => is_subclass_of($class, WriteTool::class))
                ->map(fn ($class) => (string) Container::getInstance()->make($class)->name())
                ->values()
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * What a person sees for these arguments anywhere (cards, the control
     * panel's Details): null to show nothing, else the arguments to show.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null
     */
    public static function shown(string $tool, array $arguments): ?array
    {
        $mode = (string) config('statamic-converse.card_arguments', 'none');

        if ($mode === 'raw' || ! static::describesItself($tool)) {
            return $arguments;
        }

        return $mode === 'readable' ? static::readable($arguments) : null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, string>
     */
    public static function readable(array $arguments): array
    {
        $shown = [];

        foreach ($arguments as $name => $value) {
            $text = match (true) {
                $value === null || $value === '' || $value === [] => null,
                in_array($name, ['entries', 'entry'], true) => static::entries((array) $value),
                is_bool($value) => $value ? 'yes' : 'no',
                is_scalar($value) => (string) $value,
                is_array($value) && array_is_list($value) && collect($value)->every(fn ($item) => is_scalar($item)) => implode(', ', $value),
                is_array($value) => static::pairs($value),
                default => null,
            };

            if ($text !== null && $text !== '') {
                $shown[(string) $name] = Str::limit(preg_replace('/\s+/', ' ', $text), 300, '…');
            }
        }

        return $shown;
    }

    /**
     * @param  array<int, mixed>  $references
     */
    protected static function entries(array $references): string
    {
        $names = collect($references)->take(10)->map(function ($reference) {
            $entry = is_string($reference) ? rescue(fn () => Entry::find($reference), null, report: false) : null;

            return $entry ? $entry->get('title').' ('.$entry->slug().')' : (string) $reference;
        });

        return $names->implode(', ').(count($references) > 10 ? ' and '.(count($references) - 10).' more' : '');
    }

    /**
     * Field lists ([{handle, value}]) and other small structures, as
     * "handle: value" pairs.
     *
     * @param  array<array-key, mixed>  $value
     */
    protected static function pairs(array $value): string
    {
        return collect($value)->map(function ($item, $key) {
            if (is_array($item) && isset($item['handle'])) {
                return $item['handle'].': '.(is_scalar($item['value'] ?? null) ? (string) $item['value'] : json_encode($item['value'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }

            return (is_string($key) ? "{$key}: " : '').(is_scalar($item) ? (string) $item : json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        })->implode('; ');
    }
}
