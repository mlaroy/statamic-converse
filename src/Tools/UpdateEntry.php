<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\EditsBardSets;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Support\Str;
use Stringable;

/**
 * Pro: changes one or more simple fields on one entry (text, textarea,
 * markdown, numbers, toggles, dates, options, slug, title). Values are
 * checked against the entry's blueprint like the control panel's form.
 * Collections with revisions follow the add-on's revisions setting: refused,
 * or saved as a working copy.
 */
class UpdateEntry extends WriteTool
{
    use EditsBardSets;
    use EditsFields;
    use ProOnly;

    public function name(): string
    {
        return 'update_entry_fields';
    }

    public function description(): Stringable|string
    {
        return 'Change one or more fields on one entry: text, textarea, markdown, numbers, toggles, dates, options, slug, title, rich text (Bard, written as Markdown) and assets (existing files by path). Call describe_collection first for the field handles and options. For Bard, mode "append" or "prepend" adds text and keeps everything else; for assets, mode "append" adds files and "remove" takes them off, and "alt" sets their alt text. To change sets inside a Bard field (a set\'s values, add, remove or move a set), use "sets" with the ids get_entry shows. Replicators, grids and entry links can\'t be changed yet.';
    }

    protected function approvalReason(Request $request): string
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $reference = trim((string) ($request['entry'] ?? ''));

        if (! $user) {
            return "Change fields on \"{$reference}\".\n\nNo one is signed in as a Statamic user for this chat, so this change can't run.";
        }

        $plan = $this->plan($user, $request);

        if (is_string($plan)) {
            return "Change fields on \"{$reference}\".\n\nThis will be refused: {$plan}";
        }

        $count = max(1, count($plan['changes']));
        $lines = collect($plan['changes'])->flatMap(fn (array $change, string $handle): array => $change['lines']
            ? array_map(fn (string $line): string => "• {$change['label']}: {$line}", $change['lines'])
            : ["• {$change['label']}: {$change['shown_before']} → {$change['shown_after']}"])
            ->concat(collect($plan['alts'])->map(fn (array $alt): string => "• Alt text on {$alt['asset']->basename()}: {$this->preview($alt['asset']->get('alt'))} → {$this->newAlt($alt['alt'])}"));

        return "Change {$count} ".Str::plural('field', $count)." on {$this->label($plan['entry'])}:\n".$lines->implode("\n")
            .($plan['entry']->revisionsEnabled() ? "\n\nThis collection uses revisions, so it's saved as a working copy for review." : '');
    }

    public function plannedChanges(Request $request): array
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $plan = $user ? $this->plan($user, $request) : 'nobody';

        return is_string($plan) ? [] : [[
            'entry' => $plan['entry'],
            'after' => collect($plan['changes'])->map(fn (array $change) => $change['after'])->all(),
        ]];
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
            $this->forgetPlan($plan);

            return $this->error($problem);
        }

        if (is_string($plan)) {
            return $this->error($plan.' Nothing was changed.');
        }

        /** @var EntryContract $entry */
        $entry = $plan['entry'];

        foreach ($plan['changes'] as $handle => $change) {
            match (true) {
                $handle === 'slug' => $entry->slug($change['after']),
                $handle === 'date' && $entry->collection()->dated() => $entry->date($entry->blueprint()->field('date')->fieldtype()->augment($change['stored'])),
                $change['stored'] === null => $entry->remove($handle),
                default => $entry->set($handle, $change['stored']),
            };
        }

        $savedAs = $this->saveAs($entry, $user);
        $this->saveAlts($plan['alts']);

        return json_encode([
            'changed' => array_keys($plan['changes']),
            'entry' => $this->summarize($entry),
            'saved_as' => $savedAs,
            'by' => $this->userName($user),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{entry: EntryContract, changes: array<string, array{label: string, before: mixed, after: mixed, stored: mixed, shown_before: string, shown_after: string}>, alts: array<string, mixed>}|string
     */
    protected function plan(StatamicUser $user, Request $request): array|string
    {
        $reference = trim((string) ($request['entry'] ?? ''));
        $collection = $request['collection'] ?? null;
        $entry = $this->findEntry($user, $reference, $collection);

        if (! $entry) {
            return $this->missingEntry($user, $reference, $collection);
        }

        if ($refusal = $this->refusal($user, $entry, ['edit'])) {
            return $refusal;
        }

        $requested = $this->requestedFields($request['fields'] ?? []);

        if ($requested === [] && empty($request['sets'])) {
            return 'Say which fields to change and their new values.';
        }

        $current = $this->editable($entry);
        $blueprint = $current->blueprint();
        $dated = $current->collection()->dated();

        $stored = [
            ...$current->data()->except(['updated_by', 'updated_at'])->all(),
            'slug' => $current->slug(),
            ...($dated && $current->date() ? ['date' => $current->date()->format($current->hasTime() ? 'Y-m-d H:i' : 'Y-m-d')] : []),
        ];

        $values = $stored;
        $options = $this->requestedOptions($request['fields'] ?? []);
        $alts = [];

        foreach ($requested as $handle => $value) {
            if ($refusal = $this->fieldRefusal($blueprint, $handle)) {
                return $refusal;
            }

            $field = $blueprint->field($handle);
            [$parsed, $error, $added] = $this->parseFieldValue($field, $value, $user, $options[$handle]['mode'] ?? 'replace', $stored[$handle] ?? null);

            if ($error) {
                return $error;
            }

            [$fieldAlts, $error] = $this->plannedAlts($field, $added, $options[$handle]['alt'] ?? null, $user);

            if ($error) {
                return $error;
            }

            $alts += $fieldAlts;

            $values[$handle] = $handle === 'slug' && $parsed ? Str::slug((string) $parsed, '-', Site::get($current->locale())?->lang()) : $parsed;
        }

        // Changes to sets inside Bard fields.
        $setPlan = $this->planSetOperations($blueprint, $values, $request['sets'] ?? [], $user);

        if (is_string($setPlan)) {
            return $setPlan;
        }

        foreach ($setPlan['values'] as $handle => $nodes) {
            if (array_key_exists($handle, $requested)) {
                return "Change the text of \"{$blueprint->field($handle)->display()}\" or its sets, not both in one request.";
            }

            $values[$handle] = $nodes;
        }

        $changing = [...array_keys($requested), ...array_keys($setPlan['values'])];

        [$processed, $errors] = $this->validateFields(
            $blueprint,
            $values,
            $changing,
            Entry::updateRules($current->collection(), $current),
            ['id' => (string) $current->id(), 'collection' => $current->collectionHandle(), 'site' => $current->locale()],
        );

        if ($errors !== []) {
            return 'Those values don\'t fit the blueprint: '.implode(' ', $errors);
        }

        if (isset($requested['slug']) && $values['slug'] !== $current->slug()) {
            $taken = Entry::query()->where('collection', $current->collectionHandle())->where('site', $current->locale())->where('slug', $values['slug'])->first();

            if ($taken && $taken->id() !== $current->id()) {
                return "There's already an entry with the slug \"{$values['slug']}\" in this collection.";
            }
        }

        $changes = [];

        foreach ($changing as $handle) {
            $after = $handle === 'slug' ? $values['slug'] : ($processed[$handle] ?? null);
            $before = $stored[$handle] ?? null;

            if (json_encode($before) === json_encode($after)) {
                continue;
            }

            $field = $blueprint->field($handle);

            $changes[$handle] = [
                'label' => (string) $field->display(),
                'before' => $before,
                'after' => $handle === 'date' ? $values['date'] : $after,
                'stored' => $after,
                'lines' => $setPlan['lines'][$handle] ?? null,
                'shown_before' => $this->describeValue($field, $before),
                'shown_after' => $this->describeNewValue($field, $handle === 'date' ? $values['date'] : $after),
            ];
        }

        if ($changes === [] && $alts === []) {
            return 'Those fields already have those values, so there\'s nothing to change.';
        }

        return ['entry' => $current, 'changes' => $changes, 'alts' => $alts];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'entry' => $schema->string()->required()->description('The entry\'s id, slug, URL or exact title.'),
            'collection' => $schema->string()->description('Collection handle, if you know it.'),
            'fields' => $schema->array()->items($schema->object([
                'handle' => $schema->string()->required()->description('The field\'s handle, from describe_collection.'),
                'value' => $schema->string()->required()->description('The new value. Numbers and true/false as text; dates as 2026-12-31; several options separated by commas; Bard as Markdown; assets as paths separated by commas; empty to clear.'),
                'mode' => $schema->string()->enum(['replace', 'append', 'prepend', 'remove'])->description('Leave out to replace. Bard: append or prepend. Assets: append or remove.'),
                'alt' => $schema->string()->description('Assets only: alt text for the files being added.'),
            ]))->description('The fields to change.'),
            'sets' => $schema->array()->items($schema->object([
                'field' => $schema->string()->required()->description('The Bard field\'s handle.'),
                'action' => $schema->string()->enum(['update', 'add', 'remove', 'move'])->required(),
                'set_id' => $schema->string()->description('update, remove, move: the set\'s id from get_entry ([set: … id=…]), or "set 2".'),
                'type' => $schema->string()->description('add: the set type\'s handle.'),
                'position' => $schema->string()->description('add, move: "start", "end", or "before"/"after" an anchor: "paragraph 2", "heading 1", "block 3", or a set id.'),
                'values' => $schema->array()->items($schema->object([
                    'handle' => $schema->string()->required(),
                    'value' => $schema->string()->required(),
                ]))->description('update, add: the set\'s field values, written as for fields.'),
            ]))->description('Changes to sets inside a Bard field, one operation each. Only what you name changes; all other sets and text stay as they are.'),
        ];
    }
}
