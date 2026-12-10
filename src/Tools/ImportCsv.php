<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\ApprovalText;
use Cascadia\StatamicConverse\Support\BardContent;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Support\CsvFile;
use Cascadia\StatamicConverse\Support\ValueSafety;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Cascadia\StatamicConverse\Tools\Concerns\HandlesTerms;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Cascadia\StatamicConverse\Tools\Concerns\ReadsChatCsv;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Collection as CollectionContract;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;
use Statamic\Facades\Taxonomy;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Support\Str;
use Stringable;
use Throwable;

/**
 * Pro: creates and updates entries from a CSV attached in the chat, in one
 * approval. The server reads the file; the model only maps columns to
 * fields and says how rows find their entries.
 *
 * - Updates only touch mapped columns, and blank cells leave a value alone
 *   unless blank_cells is "clear".
 * - New entries are drafts unless the person asks to publish (and may).
 * - Each row is checked on its own (permissions, the blueprint, options,
 *   terms) and goes in whole or not at all; problem rows are skipped with
 *   a reason.
 *
 * previewImport() is the same plan without changing anything (preview_csv_import).
 */
class ImportCsv extends WriteTool
{
    use EditsFields;
    use HandlesTerms;
    use ProOnly;
    use ReadsChatCsv;

    /** Rows listed by kind on the card and in a preview. */
    public const LISTED = 15;

    public function name(): string
    {
        return 'import_csv';
    }

    public function description(): Stringable|string
    {
        return 'Create and update entries from a CSV attached in this chat, in one approval. Use exactly the mapping and options you showed the person with preview_csv_import. New entries are drafts unless the person asked to publish them.';
    }

    protected function approvalReason(Request $request): string
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();

        if (! $user) {
            return "Import entries from a CSV.\n\nNo one is signed in as a Statamic user for this chat, so this change can't run.";
        }

        $plan = $this->plan($user, $request);

        if (is_string($plan)) {
            return "Import entries from a CSV.\n\nThis will be refused: {$plan}";
        }

        $count = fn (string $status) => collect($plan['rows'])->where('status', $status)->count();
        [$updates, $creates, $skipped, $unchanged] = [$count('update'), $count('create'), $count('skipped'), $count('unchanged')];

        $summary = collect([
            $updates ? "update {$updates}" : null,
            $creates ? "create {$creates}" : null,
        ])->filter()->implode(' and ');

        $heading = Str::ucfirst($summary).' '.Str::plural('entry', $updates + $creates)." in {$plan['collection']->title()} from {$plan['file']}"
            .($skipped ? "; {$skipped} ".Str::plural('row', $skipped).' skipped' : '')
            .($unchanged ? "; {$unchanged} already up to date" : '').'.';

        if ($creates) {
            $heading .= $plan['publish'] ? ' New entries will be published.' : ' New entries are saved as drafts.';
        }

        // Rows with HTML or links are named here, however far down they are.
        $flagged = collect($plan['rows'])->whereIn('status', ['update', 'create'])
            ->map(fn (array $row) => ['row' => $row['row'], 'notes' => $this->rowWarnings($row, $plan['blueprint'])])
            ->filter(fn (array $row) => $row['notes'] !== [])
            ->values();

        if ($flagged->isNotEmpty()) {
            $heading .= "\n".$flagged->count().' '.($flagged->count() === 1 ? 'row contains' : 'rows contain').' HTML or links, so check '.($flagged->count() === 1 ? 'it' : 'them').': '
                .$flagged->take(8)->map(fn (array $row) => "row {$row['row']} (".implode('; ', $row['notes']).')')->implode(', ')
                .($flagged->count() > 8 ? ', and rows '.$flagged->slice(8)->take(40)->pluck('row')->implode(', ').($flagged->count() > 48 ? ' and '.($flagged->count() - 48).' more' : '') : '')
                .'.';
        }

        $lines = collect($plan['rows'])
            ->whereIn('status', ['update', 'create', 'skipped'])
            ->groupBy('status')
            ->flatMap(fn ($rows) => $rows->take(self::LISTED)->map(fn (array $row) => $this->line($row, $plan['blueprint']))->concat($rows->count() > self::LISTED ? ['• …and '.($rows->count() - self::LISTED).' more '.$rows->first()['status'].' rows'] : []))
            ->implode("\n");

        return ApprovalText::fit($heading."\n".$lines);
    }

    public function plannedChanges(Request $request): array
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $plan = $user ? $this->plan($user, $request) : 'nobody';

        if (is_string($plan)) {
            return [];
        }

        return collect($plan['rows'])->map(fn (array $row) => match ($row['status']) {
            'update' => ['entry' => $row['entry'], 'after' => collect($row['changes'])->map(fn ($change) => $change['after'])->all()],
            'create' => ['subject' => ['id' => null, 'title' => $row['title'], 'collection' => $plan['collection']->handle(), 'site' => $plan['site']], 'before' => [], 'after' => $row['values']],
            default => null,
        })->filter()->values()->all();
    }

    /**
     * What the import would do, without doing it (preview_csv_import).
     *
     * @return array<string, mixed>
     */
    public function previewImport(StatamicUser $user, Request $request): array
    {
        $plan = $this->plan($user, $request);

        if (is_string($plan)) {
            return ['error' => $plan];
        }

        $rows = collect($plan['rows']);
        $list = fn (string $status, callable $map) => $rows->where('status', $status)->take(self::LISTED)->map($map)->values()->all();

        return [
            'file' => $plan['file'],
            'collection' => $plan['collection']->handle(),
            'site' => $plan['site'],
            'match_by' => $plan['match_by'],
            'counts' => [
                'create' => $rows->where('status', 'create')->count(),
                'update' => $rows->where('status', 'update')->count(),
                'unchanged' => $rows->where('status', 'unchanged')->count(),
                'skipped' => $rows->where('status', 'skipped')->count(),
            ],
            'new_entries' => $plan['publish'] ? 'published' : 'drafts',
            'create' => $list('create', fn ($row) => ['row' => $row['row'], 'title' => $row['title'], 'values' => collect($row['values'])->map(fn ($value, $handle) => $this->describeValue($plan['blueprint']->field($handle) ?? new Field($handle, []), $value))->all()]),
            'update' => $list('update', fn ($row) => ['row' => $row['row'], 'entry' => $this->label($row['entry']), 'changes' => collect($row['changes'])->mapWithKeys(fn ($change) => [$change['label'] => "{$change['shown_before']} → {$change['shown_after']}"])->all()]),
            'skipped' => $rows->where('status', 'skipped')->take(50)->map(fn ($row) => array_filter(['row' => $row['row'], 'key' => $row['key'] ?? null, 'title' => $row['title'] ?? null, 'reason' => $row['reason']], fn ($v) => $v !== null && $v !== ''))->values()->all(),
        ];
    }

    public function handle(Request $request): Stringable|string
    {
        if ($pro = $this->proRefusal()) {
            return json_encode(['error' => $pro]);
        }

        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage().' Nothing was imported.');
        }

        $plan = $this->plan($user, $request);

        if ($problem = $this->approvedPlanProblem($request, $plan)) {
            $this->forgetPlan($plan);

            return $this->error($problem);
        }

        if (is_string($plan)) {
            return $this->error($plan.' Nothing was imported.');
        }

        $report = ['created' => [], 'updated' => [], 'unchanged' => 0, 'skipped' => [], 'failed' => []];

        foreach ($plan['rows'] as $row) {
            try {
                match ($row['status']) {
                    'create' => $report['created'][] = ['row' => $row['row'], ...$this->summarize($this->create($user, $plan, $row))],
                    'update' => $report['updated'][] = ['row' => $row['row'], ...$this->summarize($this->update($user, $row)), 'fields' => array_keys($row['changes'])],
                    'unchanged' => $report['unchanged']++,
                    default => $report['skipped'][] = ['row' => $row['row'], 'reason' => $row['reason']],
                };
            } catch (Throwable $e) {
                report($e);
                $report['failed'][] = ['row' => $row['row'], 'reason' => 'It couldn\'t be saved: '.$e->getMessage()];
            }
        }

        $report['created'] = array_slice($report['created'], 0, 50);
        $report['updated'] = array_slice($report['updated'], 0, 50);
        $report['by'] = $this->userName($user);

        return json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>  $row
     */
    protected function create(StatamicUser $user, array $plan, array $row): EntryContract
    {
        /** @var CollectionContract $collection */
        $collection = $plan['collection'];
        $values = collect($row['values']);

        $entry = Entry::make()
            ->id(Stache::generateId())
            ->collection($collection)
            ->locale($plan['site'])
            ->published($plan['publish']);

        if ($row['slug'] !== null) {
            $entry->slug($row['slug']);
        }

        if ($collection->dated()) {
            $date = $values->pull('date');
            $entry->date($date ? $collection->entryBlueprint()->field('date')->fieldtype()->augment($date) : now());
        }

        $entry->data($values->except(['slug', 'published', 'blueprint'])->filter(fn ($value) => $value !== null)->all());

        if (($structure = $collection->structure()) && ! $collection->orderable()) {
            $tree = $structure->in($plan['site']);
            $entry->afterSave(fn ($entry) => $tree->appendTo(null, $entry)->save());
        }

        $entry->revisionsEnabled()
            ? $entry->store(['message' => 'Imported from a CSV by the assistant', 'user' => $user])
            : $entry->updateLastModified($user)->save();

        return $entry;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function update(StatamicUser $user, array $row): EntryContract
    {
        /** @var EntryContract $entry */
        $entry = $row['entry'];

        // The change log's "before" values, taken before anything is set.
        Container::getInstance()->make(ChangeRecorder::class)->seen($entry);

        foreach ($row['changes'] as $handle => $change) {
            match (true) {
                $handle === 'slug' => $entry->slug($change['after']),
                $handle === 'date' && $entry->collection()->dated() => $entry->date($entry->blueprint()->field('date')->fieldtype()->augment($change['after'])),
                $change['after'] === null => $entry->remove($handle),
                default => $entry->set($handle, $change['after']),
            };
        }

        $this->saveAs($entry, $user, 'Imported from a CSV by the assistant');

        return $entry;
    }

    /**
     * Everything the import would do, row by row, or why it can't run.
     *
     * @return array<string, mixed>|string
     */
    protected function plan(StatamicUser $user, Request $request): array|string
    {
        $csv = $this->chatCsv($request);

        if (is_string($csv)) {
            return $csv;
        }

        [$file, $name] = $csv;

        $reference = trim((string) ($request['collection'] ?? ''));
        $collection = $this->viewableCollections($user)->first(fn (CollectionContract $collection) => $collection->handle() === $reference || strcasecmp($collection->title(), $reference) === 0);

        if (! $collection) {
            return "There's no collection [{$reference}] that {$this->userName($user)} can view.";
        }

        $site = trim((string) ($request['site'] ?? '')) ?: ($collection->sites()->contains(Site::default()->handle()) ? Site::default()->handle() : $collection->sites()->first());

        if (! $collection->sites()->contains($site)) {
            return "{$collection->title()} isn't used on the site [{$site}].";
        }

        $blueprint = $collection->entryBlueprint();
        $mapping = $this->mapping($user, $request, $file, $blueprint, $collection);

        if (is_string($mapping)) {
            return $mapping;
        }

        $matchBy = trim((string) ($request['match_by'] ?? ''));

        if (! in_array($matchBy, array_values($mapping), true)) {
            return 'match_by must be one of the mapped fields ('.implode(', ', array_unique(array_values($mapping))).'), so each row can find its entry.';
        }

        $flag = fn (string $key, bool $default) => filter_var($request[$key] ?? $default, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
        $create = $flag('create_missing', true);
        $updateExisting = $flag('update_existing', true);
        $publish = $flag('publish', false);
        $clear = strtolower(trim((string) ($request['blank_cells'] ?? 'keep'))) === 'clear';

        // Drafts are fine in collections with revisions; publishing them
        // isn't, the same as publish_entries.
        if ($publish && $collection->revisionsEnabled()) {
            return "{$collection->title()} uses revisions, so new entries can only be drafts here (publish them in the control panel, where they go through review). Leave publish off.";
        }

        if ($publish && ! Gate::forUser($user)->allows('publish', Entry::make()->collection($collection)->locale($site))) {
            return "{$this->userName($user)} doesn't have permission to publish {$collection->title()} entries, so new entries can only be drafts. Leave publish off.";
        }

        $existing = Entry::query()->where('collection', $collection->handle())->where('site', $site)->get();
        $index = $existing->groupBy(fn (EntryContract $entry) => $this->keyOf($entry, $matchBy));
        $seen = [];
        $plannedSlugs = [];
        $rows = [];

        $columns = array_keys($mapping, $matchBy, true);
        $titleColumn = array_search('title', $mapping, true);

        foreach ($file->rows as $cells) {
            $number = (int) $cells['_row'];
            $raw = trim((string) ($cells[$columns[0]] ?? ''));
            $key = $this->normaliseKey($raw, $matchBy);
            $row = $this->matchRow($user, $number, $key, $matchBy, $cells, $mapping, $index, $seen, $updateExisting, $create, $clear, $collection, $blueprint, $site, $plannedSlugs);

            // Skipped rows say which row they are, from the CSV itself.
            if ($row['status'] === 'skipped') {
                $row['key'] = $raw;
                $row['title'] = $titleColumn !== false ? trim((string) ($cells[$titleColumn] ?? '')) : null;
            }

            $rows[] = $row;
        }

        if (collect($rows)->whereIn('status', ['create', 'update'])->isEmpty()) {
            $reasons = collect($rows)->where('status', 'skipped')->take(5)->map(fn ($row) => "row {$row['row']}: {$row['reason']}")->implode('; ');

            return 'Nothing to import: every row is already up to date or skipped'.($reasons !== '' ? " ({$reasons})" : '').'.';
        }

        return [
            'file' => $name,
            'collection' => $collection,
            'blueprint' => $blueprint,
            'site' => $site,
            'match_by' => $matchBy,
            'publish' => $publish,
            'rows' => $rows,
        ];
    }

    /**
     * What happens to one row. Entries the person can't view are never
     * updated or named, but still count as taken, so no duplicate is made.
     *
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $mapping
     * @param  Collection<string, Collection<int, EntryContract>>  $index
     * @param  array<string, int>  $seen
     * @param  array<string, true>  $plannedSlugs
     * @return array<string, mixed>
     */
    protected function matchRow(StatamicUser $user, int $number, string $key, string $matchBy, array $cells, array $mapping, $index, array &$seen, bool $updateExisting, bool $create, bool $clear, CollectionContract $collection, Blueprint $blueprint, string $site, array &$plannedSlugs): array
    {
        if ($key === '') {
            return $this->skipped($number, "it has no {$matchBy}");
        }

        if (isset($seen[$key])) {
            return $this->skipped($number, "it has the same {$matchBy} as row {$seen[$key]}");
        }

        $seen[$key] = $number;
        $matches = $index->get($key, collect());

        if ($matches->contains(fn (EntryContract $entry) => ! Gate::forUser($user)->allows('view', $entry))) {
            return $this->skipped($number, 'it matches an entry you can\'t view');
        }

        if ($matches->count() > 1) {
            return $this->skipped($number, "more than one entry has that {$matchBy}");
        }

        if ($matches->isNotEmpty()) {
            return $updateExisting ? $this->updateRow($user, $number, $cells, $mapping, $matches->first(), $clear) : $this->skipped($number, 'it matches an existing entry and updating is off');
        }

        return $create ? $this->createRow($user, $number, $cells, $mapping, $collection, $blueprint, $site, $plannedSlugs) : $this->skipped($number, 'no entry matches it and creating is off');
    }

    /**
     * Columns to fields, checked against the CSV and the blueprint.
     *
     * @return array<string, string>|string column => field handle
     */
    protected function mapping(StatamicUser $user, Request $request, CsvFile $file, Blueprint $blueprint, CollectionContract $collection): array|string
    {
        $mapping = [];

        foreach ((array) ($request['mapping'] ?? []) as $pair) {
            $column = trim((string) ($pair['column'] ?? ''));
            $field = trim((string) ($pair['field'] ?? ''));

            if ($column === '' || $field === '') {
                continue;
            }

            if (! in_array($column, $file->headers, true)) {
                return "The CSV has no column \"{$column}\". Its columns: ".implode(', ', $file->headers).'.';
            }

            if (in_array($field, $mapping, true)) {
                return "Two columns are mapped to \"{$field}\".";
            }

            $terms = $blueprint->field($field)?->type() === 'terms';

            if (! in_array($field, ['id', 'slug'], true) && ! $terms && ($refusal = $this->fieldRefusal($blueprint, $field))) {
                return $refusal;
            }

            if ($terms && ($refusal = $this->termsFieldRefusal($user, $blueprint->field($field)))) {
                return $refusal;
            }

            $mapping[$column] = $field;
        }

        return $mapping === [] ? 'Map at least one column to a field (see describe_collection for the fields).' : $mapping;
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $mapping
     * @return array<string, mixed>
     */
    protected function updateRow(StatamicUser $user, int $number, array $cells, array $mapping, EntryContract $entry, bool $clear): array
    {
        if ($refusal = $this->refusal($user, $entry, ['edit'])) {
            return $this->skipped($number, rtrim($refusal, '.'));
        }

        $entry = $this->editable($entry);

        $blueprint = $entry->blueprint();
        $dated = $entry->collection()->dated();
        $stored = [
            ...$entry->data()->except(['updated_by', 'updated_at'])->all(),
            'slug' => $entry->slug(),
            ...($dated && $entry->date() ? ['date' => $entry->date()->format($entry->hasTime() ? 'Y-m-d H:i' : 'Y-m-d')] : []),
        ];

        [$values, $changing, $error] = $this->cellValues($user, $cells, $mapping, $blueprint, $stored, $clear);

        if ($error) {
            return $this->skipped($number, $error);
        }

        if ($changing === []) {
            return ['row' => $number, 'status' => 'unchanged', 'entry' => $entry];
        }

        [$processed, $errors] = $this->validateFields($blueprint, $values, $changing, Entry::updateRules($entry->collection(), $entry), ['id' => (string) $entry->id(), 'collection' => $entry->collectionHandle(), 'site' => $entry->locale()]);

        if ($errors !== []) {
            return $this->skipped($number, implode(' ', $errors));
        }

        $changes = [];

        foreach ($changing as $handle) {
            $before = $stored[$handle] ?? null;
            $after = in_array($handle, ['slug', 'date'], true) ? $values[$handle] : ($processed[$handle] ?? null);

            if (json_encode($before) === json_encode($after)) {
                continue;
            }

            $field = $blueprint->field($handle) ?? new Field($handle, []);
            $changes[$handle] = ['label' => (string) ($blueprint->field($handle)?->display() ?? $handle), 'before' => $before, 'after' => $after, 'shown_before' => $this->describeValue($field, $before), 'shown_after' => $this->describeNewValue($field, $after)];
        }

        if (isset($changes['slug']) && Entry::query()->where('collection', $entry->collectionHandle())->where('site', $entry->locale())->where('slug', $changes['slug']['after'])->first()) {
            return $this->skipped($number, "another entry already has the slug \"{$changes['slug']['after']}\"");
        }

        return $changes === []
            ? ['row' => $number, 'status' => 'unchanged', 'entry' => $entry]
            : ['row' => $number, 'status' => 'update', 'entry' => $entry, 'changes' => $changes];
    }

    /**
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $mapping
     * @param  array<string, true>  $plannedSlugs
     * @return array<string, mixed>
     */
    protected function createRow(StatamicUser $user, int $number, array $cells, array $mapping, CollectionContract $collection, Blueprint $blueprint, string $site, array &$plannedSlugs): array
    {
        if (! Gate::forUser($user)->allows('create', [EntryContract::class, $collection, Site::get($site)])) {
            return $this->skipped($number, "{$this->userName($user)} can't create {$collection->title()} entries");
        }

        [$values, , $error] = $this->cellValues($user, $cells, $mapping, $blueprint, [], false);

        if ($error) {
            return $this->skipped($number, $error);
        }

        unset($values['id']);
        $title = trim((string) ($values['title'] ?? ''));

        if ($title === '' && ! $collection->autoGeneratesTitles()) {
            return $this->skipped($number, 'a new entry needs a title');
        }

        $slug = $values['slug'] ?? ($title !== '' ? Str::slug($title, '-', Site::get($site)?->lang()) : null);

        if ($slug !== null) {
            if (isset($plannedSlugs[$slug]) || Entry::query()->where('collection', $collection->handle())->where('site', $site)->where('slug', $slug)->first()) {
                return $this->skipped($number, "another entry already has the slug \"{$slug}\"");
            }

            $values['slug'] = $slug;
        }

        $values = $this->withDefaultDate($blueprint, $collection, $values);

        [$processed, $errors] = $this->validateFields($blueprint, $values, $blueprint->fields()->all()->keys()->all(), Entry::createRules($collection, Site::get($site)), ['collection' => $collection->handle(), 'site' => $site]);

        if ($errors !== []) {
            return $this->skipped($number, implode(' ', $errors));
        }

        if ($slug !== null) {
            $plannedSlugs[$slug] = true;
        }

        $stored = collect($processed)->only(array_keys($values))->all();

        if (array_key_exists('date', $values)) {
            $stored['date'] = $values['date'];
        }

        return ['row' => $number, 'status' => 'create', 'title' => $title !== '' ? $title : '(generated title)', 'slug' => $slug, 'values' => $stored];
    }

    /**
     * The row's mapped cells as stored values.
     *
     * @param  array<string, string>  $cells
     * @param  array<string, string>  $mapping
     * @param  array<string, mixed>  $stored  The entry's current values (empty for a new entry).
     * @return array{0: array<string, mixed>, 1: list<string>, 2: ?string} All values, the fields changing, and an error.
     */
    protected function cellValues(StatamicUser $user, array $cells, array $mapping, Blueprint $blueprint, array $stored, bool $clear): array
    {
        $values = $stored;
        $changing = [];

        foreach ($mapping as $column => $handle) {
            $cell = (string) ($cells[$column] ?? '');

            if ($handle === 'id') {
                $values['id'] = $cell;

                continue;
            }

            if ($cell === '' && (! $clear || $stored === [])) {
                continue;
            }

            if ($handle === 'slug') {
                $values['slug'] = $cell === '' ? null : Str::slug($cell);
                $changing[] = 'slug';

                continue;
            }

            $field = $blueprint->field($handle);

            [$parsed, $error] = $field->type() === 'terms'
                ? $this->termsValue($field, $cell)
                : array_slice($this->parseFieldValue($field, $cell, $user, 'replace', $stored[$handle] ?? null), 0, 2);

            if ($error) {
                return [[], [], "{$column}: {$error}"];
            }

            $values[$handle] = $parsed;
            $changing[] = $handle;
        }

        return [$values, $changing, null];
    }

    /**
     * Terms named in a cell ("Waterfront, Downtown"), as the field stores them.
     *
     * @return array{0: mixed, 1: ?string}
     */
    protected function termsValue(Field $field, string $cell): array
    {
        $names = array_values(array_filter(array_map('trim', preg_split('/[,;|]/', $cell))));

        if ($names === []) {
            return [null, null];
        }

        $taxonomies = $this->fieldTaxonomies($field);
        $values = [];

        foreach ($names as $name) {
            $found = null;

            foreach ($taxonomies as $handle) {
                if (($taxonomy = Taxonomy::findByHandle($handle)) && ($term = $this->findTerm($taxonomy, $name))) {
                    $found = count($taxonomies) > 1 ? "{$handle}::{$term->slug()}" : $term->slug();
                    break;
                }
            }

            if ($found === null) {
                return [null, "there's no term \"{$name}\" (add it first with create_term)"];
            }

            $values[] = $found;
        }

        $values = array_values(array_unique($values));

        if ((int) $field->get('max_items') === 1) {
            return count($values) > 1 ? [null, "\"{$field->display()}\" only holds one term"] : [$values[0], null];
        }

        return [$values, null];
    }

    protected function keyOf(EntryContract $entry, string $matchBy): string
    {
        $value = match ($matchBy) {
            'id' => $entry->id(),
            'slug' => $entry->slug(),
            default => $entry->get($matchBy),
        };

        return $this->normaliseKey(is_scalar($value) ? (string) $value : '', $matchBy);
    }

    protected function normaliseKey(string $value, string $matchBy): string
    {
        $value = trim($value);

        return match ($matchBy) {
            'title' => mb_strtolower($value),
            'slug' => Str::slug($value),
            default => $value,
        };
    }

    /**
     * @return array{row: int, status: string, reason: string}
     */
    protected function skipped(int $row, string $reason): array
    {
        return ['row' => $row, 'status' => 'skipped', 'reason' => $reason];
    }

    /**
     * What a row's new values contain that the person should see: "Body:
     * contains HTML", "Website: contains links: https://…".
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    protected function rowWarnings(array $row, Blueprint $blueprint): array
    {
        $values = $row['status'] === 'update'
            ? collect($row['changes'] ?? [])->mapWithKeys(fn ($change, $handle) => [$change['label'] => $change['after']])->all()
            : collect($row['values'] ?? [])->mapWithKeys(fn ($value, $handle) => [(string) ($blueprint->field($handle)?->display() ?? $handle) => $value])->all();

        $notes = [];

        foreach ($values as $label => $value) {
            $warnings = match (true) {
                is_string($value) => ValueSafety::warnings($value),
                is_array($value) && BardContent::looksLikeBard($value) => ($links = ValueSafety::bardLinks($value)) ? ['contains links: '.ValueSafety::listOf($links)] : [],
                default => [],
            };

            if ($warnings !== []) {
                $notes[] = "{$label}: ".implode(', ', $warnings);
            }
        }

        return $notes;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function line(array $row, Blueprint $blueprint): string
    {
        return match ($row['status']) {
            'update' => "• Row {$row['row']}: {$this->label($row['entry'])}: ".collect($row['changes'])->map(fn ($change) => "{$change['label']}: {$change['shown_before']} → {$change['shown_after']}")->implode('; '),
            'create' => "• Row {$row['row']}: new \"".ValueSafety::shown((string) $row['title'], 120).'"'.(($notes = $this->rowWarnings($row, $blueprint)) ? ' (check: '.implode('; ', $notes).')' : ''),
            default => "• Row {$row['row']}".(! empty($row['key']) ? " ({$row['key']})" : '')." skipped: {$row['reason']}",
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return static::importSchema($schema);
    }

    /**
     * Shared with preview_csv_import, so both take exactly the same options.
     */
    public static function importSchema(JsonSchema $schema): array
    {
        return [
            'attachment_id' => $schema->string()->required()->description('The CSV\'s id from list_chat_files.'),
            'collection' => $schema->string()->required()->description('The collection\'s handle or title.'),
            'mapping' => $schema->array()->items($schema->object([
                'column' => $schema->string()->required()->description('A column header from inspect_csv.'),
                'field' => $schema->string()->required()->description('The field handle it fills (describe_collection), or "slug" or "id".'),
            ]))->required()->description('Which column fills which field. Unmapped columns are ignored.'),
            'match_by' => $schema->string()->required()->description('The mapped field that finds existing entries, e.g. "slug", "title" or a field like "mls".'),
            'create_missing' => $schema->boolean()->description('Create entries for rows that match nothing. Default true.'),
            'update_existing' => $schema->boolean()->description('Update entries that match. Default true.'),
            'blank_cells' => $schema->string()->enum(['keep', 'clear'])->description('"keep" (default) leaves a value alone when its cell is blank; "clear" empties it. Only clear if the person asked.'),
            'publish' => $schema->boolean()->description('Publish new entries. Only if the person asked; default false (drafts).'),
            'site' => $schema->string()->description('On a multisite, the site handle. Defaults to the main site.'),
        ];
    }
}
