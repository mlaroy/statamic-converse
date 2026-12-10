<?php

namespace Cascadia\StatamicConverse\Approvals;

use Cascadia\StatamicConverse\Support\ApprovalText;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The text of an approval card for a change to a list of entries.
 *
 * Small lists (and every list on the free edition) are a heading and one
 * line per entry. On Pro, a list longer than SummaryCards::FROM becomes a
 * summary, e.g. "Publish 40 entries in Listings on the live website.", with
 * counts, every entry that will be refused, the first few of the rest, and
 * (only when the card really shows it) a pointer to the full list in the
 * request's details. The same text goes to
 * the CP chat and to Slack, where a card's reason must stay under 2000
 * characters.
 *
 *     ApprovalList::make('Publish', 'on the live website')
 *         ->heading('Publish 3 entries on the live website:')
 *         ->add('• About [pages] (draft → published)', 'change', 'Pages')
 *         ->add('• missing (not found; will be refused)', 'refused')
 *         ->render([
 *             'change' => ['goes from draft to published', 'go from draft to published'],
 *             'unchanged' => ['is already published', 'are already published'],
 *             'refused' => 'will be refused',
 *         ]);
 */
class ApprovalList
{
    /** Lines shown from the rest of a summarised list. */
    public const SAMPLE = 5;

    /** Refused lines shown in a summary; they always come first. */
    public const MAX_REFUSED = 8;

    /** The same limit as every approval reason (Slack's is 2000, label included). */
    public const MAX_LENGTH = ApprovalText::LIMIT;

    public const MAX_LINE_LENGTH = 140;

    protected string $heading = '';

    /** @var list<array{line: string, status: string, collection: ?string}> */
    protected array $items = [];

    public function __construct(protected string $verb, protected string $where = '') {}

    public static function make(string $verb, string $where = ''): static
    {
        return new static($verb, $where);
    }

    public function heading(string $heading): static
    {
        $this->heading = $heading;

        return $this;
    }

    /**
     * @param  string  $status  'refused' lines are always listed in a summary.
     */
    public function add(string $line, string $status, ?string $collection = null): static
    {
        $this->items[] = ['line' => $line, 'status' => $status, 'collection' => $collection];

        return $this;
    }

    public function summarises(): bool
    {
        return SummaryCards::enabled() && count($this->items) > SummaryCards::FROM;
    }

    /**
     * @param  array<string, string|array{0: string, 1: string}>  $phrases  How to count each status, as one phrase or
     *                                                                      [singular, plural]: "32 go from draft to published".
     */
    public function render(array $phrases = []): string
    {
        $items = collect($this->items);

        if (! $this->summarises()) {
            return $this->heading."\n".$items->pluck('line')->implode("\n");
        }

        $refused = $items->where('status', 'refused')->values();
        $rest = $items->where('status', '!=', 'refused')->values();
        $intro = $this->intro($items)."\n".$this->counts($items, $phrases);

        // Show fewer lines until it fits; refused ones go last.
        for ($shown = self::MAX_REFUSED + self::SAMPLE; $shown >= 0; $shown--) {
            $refusedShown = min($refused->count(), self::MAX_REFUSED, $shown);
            $text = $this->compose($intro, $refused, $rest, $refusedShown, min(self::SAMPLE, $shown - $refusedShown));

            if (mb_strlen($text) <= self::MAX_LENGTH) {
                return $text;
            }
        }

        return ApprovalText::fit($text, self::MAX_LENGTH);
    }

    /**
     * @param  Collection<int, array{line: string, status: string, collection: ?string}>  $refused
     * @param  Collection<int, array{line: string, status: string, collection: ?string}>  $rest
     */
    protected function compose(string $intro, Collection $refused, Collection $rest, int $refusedShown, int $restShown): string
    {
        $sections = [];

        if ($refused->isNotEmpty()) {
            $sections[] = "Will be refused:\n".$this->lines($refused->take($refusedShown), $refused->count() - $refusedShown);
        }

        if ($rest->isNotEmpty()) {
            $sections[] = ($refused->isNotEmpty() ? "The rest include:\n" : "Including:\n").$this->lines($rest->take($restShown), $rest->count() - $restShown);
        }

        return $intro."\n\n".implode("\n\n", $sections).($this->detailsListEveryEntry() ? "\n\nEvery entry is listed in full in the request details." : '');
    }

    /**
     * Whether the card's details really list every entry. Only with
     * card_arguments = raw: "none" hides the add-on's tools' arguments and
     * "readable" names only the first 10, so pointing there would promise a
     * list the person can't see.
     */
    protected function detailsListEveryEntry(): bool
    {
        return config('statamic-converse.card_arguments', 'none') === 'raw';
    }

    /**
     * "Publish 40 entries in Listings on the live website."
     *
     * @param  Collection<int, array{line: string, status: string, collection: ?string}>  $items
     */
    protected function intro(Collection $items): string
    {
        $collections = $items->pluck('collection')->filter()->unique()->values();

        $in = match (true) {
            $collections->isEmpty() => '',
            $collections->count() <= 2 => ' in '.$collections->implode(' and '),
            default => " in {$collections->count()} collections",
        };

        $where = $this->where !== '' ? " {$this->where}" : '';

        return "{$this->verb} {$items->count()} ".Str::plural('entry', $items->count()).$in.$where.'.';
    }

    /**
     * "32 go from draft to published, 6 are already published, 2 will be refused."
     *
     * @param  Collection<int, array{line: string, status: string, collection: ?string}>  $items
     * @param  array<string, string|array{0: string, 1: string}>  $phrases
     */
    protected function counts(Collection $items, array $phrases): string
    {
        return $items->countBy('status')
            ->sortKeysUsing(fn ($a, $b) => array_search($a, array_keys($phrases), true) <=> array_search($b, array_keys($phrases), true))
            ->map(function (int $count, string $status) use ($phrases): string {
                $phrase = $phrases[$status] ?? $status;

                return $count.' '.(is_array($phrase) ? $phrase[$count === 1 ? 0 : 1] : $phrase);
            })
            ->implode(', ').'.';
    }

    /**
     * @param  Collection<int, array{line: string, status: string, collection: ?string}>  $items
     */
    protected function lines(Collection $items, int $more): string
    {
        return $items->map(fn (array $item): string => Str::limit($item['line'], self::MAX_LINE_LENGTH, '…'))
            ->when($more > 0, fn (Collection $lines) => $lines->push($lines->isEmpty() ? "{$more} entries." : "…and {$more} more."))
            ->implode("\n");
    }
}
