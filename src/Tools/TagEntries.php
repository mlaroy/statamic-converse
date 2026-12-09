<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Approvals\ApprovalList;
use Cascadia\StatamicConverse\Approvals\SummaryCards;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\HandlesTerms;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Taxonomies\Taxonomy as TaxonomyContract;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Fields\Field;
use Stringable;

/**
 * Pro: adds terms to entries, or removes them ("tag these 5 listings
 * Waterfront"). One approval for the batch, all or nothing. Uses each
 * entry's terms field for that taxonomy; refuses entries whose collection
 * doesn't use it. The terms must exist (create_term makes new ones).
 */
class TagEntries extends WriteTool
{
    use HandlesTerms;
    use ProOnly;

    public function name(): string
    {
        return 'tag_entries';
    }

    public function description(): Stringable|string
    {
        return 'Add terms to entries, or remove them (action "add" or "remove"), e.g. tag several listings "Waterfront". Pass every entry in one call; a person approves the whole batch. The terms must already exist (see list_terms; create_term adds new ones).';
    }

    protected function approvalReason(Request $request): string
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $references = $this->references($request);
        $add = $this->adding($request);
        $names = implode(', ', array_map(fn ($term) => trim((string) $term), (array) ($request['terms'] ?? [])));
        $count = count($references);
        $heading = ($add ? "Add {$names} to" : "Remove {$names} from")." {$count} ".str('entry')->plural($count).':';

        if (! $user) {
            return $heading."\n\nNo one is signed in as a Statamic user for this chat, so this change can't run.";
        }

        $setup = $this->setup($user, $request);

        if (is_string($setup)) {
            return $heading."\n\nThis will be refused: {$setup}";
        }

        $names = collect($setup['terms'])->map(fn (TermContract $term) => (string) $term->title())->implode(', ');
        $heading = ($add ? "Add {$names} to" : "Remove {$names} from")." {$count} ".str('entry')->plural($count).':';
        $list = ApprovalList::make($add ? 'Tag' : "Remove {$names} from", $add ? "with {$names}" : '')->heading($heading);

        foreach ($references as $reference) {
            $item = $this->check($user, $reference, $setup['taxonomy'], $setup['terms'], $add);

            match (true) {
                is_string($item) => $list->add("• {$reference} ({$item}; will be refused)", 'refused'),
                $item['new'] === $item['old'] => $list->add("• {$this->label($item['entry'])} (".($add ? 'already has it' : "doesn't have it").')', 'unchanged', $item['entry']->collection()?->title()),
                default => $list->add("• {$this->label($item['entry'])} (".($add ? 'adds ' : 'removes ').$this->namesChanged($item, $setup['terms']).')', 'change', $item['entry']->collection()?->title()),
            };
        }

        return $list->render([
            'change' => $add ? ['gets them', 'get them'] : ['loses them', 'lose them'],
            'unchanged' => $add ? ['already has them', 'already have them'] : ['doesn\'t have them', 'don\'t have them'],
            'refused' => 'will be refused',
        ]);
    }

    public function plannedChanges(Request $request): array
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $setup = $user ? $this->setup($user, $request) : 'nobody';

        if (is_string($setup)) {
            return [];
        }

        return collect($this->references($request))
            ->map(fn ($reference) => $this->check($user, $reference, $setup['taxonomy'], $setup['terms'], $this->adding($request)))
            ->filter(fn ($item) => is_array($item) && $item['new'] !== $item['old'])
            ->map(fn (array $item) => ['entry' => $item['entry'], 'after' => [$item['field']->handle() => $item['stored']]])
            ->values()
            ->all();
    }

    public function handle(Request $request): Stringable|string
    {
        if ($pro = $this->proRefusal()) {
            return json_encode(['error' => $pro]);
        }

        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage().' Nothing was changed.');
        }

        $plan = $this->plan($user, $request);

        if ($problem = $this->approvedPlanProblem($request, $plan)) {
            return $this->error($problem);
        }

        if (is_string($plan)) {
            return $this->error($plan.' Nothing was changed.');
        }

        [$setup, $items, $add] = [$plan['setup'], $plan['items'], $this->adding($request)];

        $changed = [];
        $unchanged = [];

        foreach ($items as $item) {
            if ($item['new'] === $item['old']) {
                $unchanged[] = (string) $item['entry']->get('title');

                continue;
            }

            $item['stored'] === null ? $item['entry']->remove($item['field']->handle()) : $item['entry']->set($item['field']->handle(), $item['stored']);
            $changed[] = [...$this->summarize($item['entry']), 'saved_as' => $this->saveAs($item['entry'], $user)];
        }

        return json_encode([
            $add ? 'tagged' : 'untagged' => $changed,
            'unchanged' => $unchanged,
            'terms' => collect($setup['terms'])->map(fn (TermContract $term) => (string) $term->title())->all(),
            'by' => $this->userName($user),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Every entry's change, or why the batch can't run (all or nothing).
     *
     * @return array{setup: array<string, mixed>, items: array<string, array<string, mixed>>}|string
     */
    protected function plan(StatamicUser $user, Request $request): array|string
    {
        $references = $this->references($request);

        if ($references === []) {
            return 'Name at least one entry.';
        }

        if (count($references) > SummaryCards::maxBatch()) {
            return 'At most '.SummaryCards::maxBatch().' entries at a time.';
        }

        $setup = $this->setup($user, $request);

        if (is_string($setup)) {
            return $setup;
        }

        $items = [];

        foreach ($references as $reference) {
            $item = $this->check($user, $reference, $setup['taxonomy'], $setup['terms'], $this->adding($request));

            if (is_string($item)) {
                return "[{$reference}]: {$item}.";
            }

            $items[$item['entry']->id()] = $item;
        }

        if (collect($items)->every(fn ($item) => $item['new'] === $item['old'])) {
            return 'Every entry already '.($this->adding($request) ? 'has' : 'lacks').' those terms, so there\'s nothing to change.';
        }

        return ['setup' => $setup, 'items' => $items];
    }

    /**
     * The taxonomy and terms, or why not.
     *
     * @return array{taxonomy: TaxonomyContract, terms: list<TermContract>}|string
     */
    protected function setup(StatamicUser $user, Request $request): array|string
    {
        $reference = trim((string) ($request['taxonomy'] ?? ''));
        $taxonomy = $this->findTaxonomy($user, $reference);

        if (! $taxonomy) {
            return "There's no taxonomy [{$reference}] that {$this->userName($user)} can view.";
        }

        $terms = [];

        foreach (array_filter(array_map('trim', array_map('strval', (array) ($request['terms'] ?? [])))) as $name) {
            $term = $this->findTerm($taxonomy, $name);

            if (! $term) {
                return "{$taxonomy->title()} has no term \"{$name}\". Add it with create_term first, or check list_terms for its exact name.";
            }

            $terms[$term->slug()] = $term;
        }

        if ($terms === []) {
            return 'Name at least one term.';
        }

        return ['taxonomy' => $taxonomy, 'terms' => array_values($terms)];
    }

    /**
     * What happens to one entry, or why it can't.
     *
     * @param  list<TermContract>  $terms
     * @return array{entry: EntryContract, field: Field, old: list<string>, new: list<string>, stored: mixed}|string
     */
    protected function check(StatamicUser $user, string $reference, TaxonomyContract $taxonomy, array $terms, bool $add): array|string
    {
        $entry = $this->findEntry($user, $reference);

        if (! $entry) {
            return $this->matchingEntries($user, $reference)->count() > 1 ? 'matches more than one entry' : 'not found';
        }

        if (! $this->usesTaxonomy($entry, $taxonomy) || ! ($field = $this->termsField($entry, $taxonomy))) {
            return "{$entry->collection()->title()} doesn't use {$taxonomy->title()}";
        }

        if (! Gate::forUser($user)->allows('edit', $entry)) {
            return "{$this->userName($user)} can't edit it";
        }

        if (in_array($field->visibility(), ['hidden', 'computed', 'read_only'], true)) {
            return "its {$field->display()} field can't be edited in the control panel";
        }

        if ($refusal = $this->refusal($user, $entry, ['edit'])) {
            return rtrim($refusal, '.');
        }

        $entry = $this->editable($entry);

        $multi = count($this->fieldTaxonomies($field)) > 1;
        $value = fn (TermContract $term) => $multi ? "{$taxonomy->handle()}::{$term->slug()}" : $term->slug();

        $old = array_values(array_filter((array) $entry->get($field->handle(), [])));
        $wanted = array_map($value, $terms);
        $new = $add ? array_values(array_unique([...$old, ...$wanted])) : array_values(array_diff($old, $wanted));

        if ((int) $field->get('max_items') === 1) {
            if (count($new) > 1) {
                return "its {$field->display()} field only holds one term";
            }

            return ['entry' => $entry, 'field' => $field, 'old' => $old, 'new' => $new, 'stored' => $new[0] ?? null];
        }

        return ['entry' => $entry, 'field' => $field, 'old' => $old, 'new' => $new, 'stored' => $new === [] ? null : $new];
    }

    /**
     * @param  array{old: list<string>, new: list<string>}  $item
     * @param  list<TermContract>  $terms
     */
    protected function namesChanged(array $item, array $terms): string
    {
        $changed = array_merge(array_diff($item['new'], $item['old']), array_diff($item['old'], $item['new']));

        return collect($terms)
            ->filter(fn (TermContract $term) => collect($changed)->contains(fn ($value) => $value === $term->slug() || str_ends_with($value, '::'.$term->slug())))
            ->map(fn (TermContract $term) => (string) $term->title())
            ->implode(', ');
    }

    protected function adding(Request $request): bool
    {
        return strtolower(trim((string) ($request['action'] ?? 'add'))) !== 'remove';
    }

    /**
     * @return list<string>
     */
    protected function references(Request $request): array
    {
        return collect((array) ($request['entries'] ?? []))
            ->map(fn ($reference): string => trim((string) $reference))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['add', 'remove'])->required()->description('"add" to tag the entries, "remove" to untag them.'),
            'taxonomy' => $schema->string()->required()->description('The taxonomy\'s handle or title, e.g. "tags".'),
            'terms' => $schema->array()->items($schema->string())->required()->description('Term slugs or titles.'),
            'entries' => $schema->array()->items($schema->string())->required()->description('Ids, slugs, URLs or exact titles of the entries, all in this one call.'),
        ];
    }
}
