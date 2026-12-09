<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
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
    use EditsFields;

    public function name(): string
    {
        return 'update_entry_fields';
    }

    public function description(): Stringable|string
    {
        return 'Change one or more fields on one entry: text, textarea, markdown, numbers, toggles, dates, options, slug or title. Call describe_collection first for the field handles and options. Rich text (Bard), replicators, grids, assets and entry links can\'t be changed yet.';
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

        $count = count($plan['changes']);
        $lines = collect($plan['changes'])->map(fn (array $change, string $handle): string => "• {$change['label']}: {$this->preview($change['before'])} → {$this->preview($change['after'])}");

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
        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage().' Nothing was changed.');
        }

        $plan = $this->plan($user, $request);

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

        return json_encode([
            'changed' => array_keys($plan['changes']),
            'entry' => $this->summarize($entry),
            'saved_as' => $savedAs,
            'by' => $this->userName($user),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{entry: EntryContract, changes: array<string, array{label: string, before: mixed, after: mixed, stored: mixed}>}|string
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

        if ($requested === []) {
            return 'Say which fields to change and their new values.';
        }

        $current = $entry->revisionsEnabled() && $entry->hasWorkingCopy() ? $entry->fromWorkingCopy() : $entry;
        $blueprint = $current->blueprint();
        $dated = $current->collection()->dated();

        $stored = [
            ...$current->data()->except(['updated_by', 'updated_at'])->all(),
            'slug' => $current->slug(),
            ...($dated && $current->date() ? ['date' => $current->date()->format($current->hasTime() ? 'Y-m-d H:i' : 'Y-m-d')] : []),
        ];

        $values = $stored;

        foreach ($requested as $handle => $value) {
            if ($refusal = $this->fieldRefusal($blueprint, $handle)) {
                return $refusal;
            }

            [$parsed, $error] = $this->parseValue($blueprint->field($handle), $value);

            if ($error) {
                return $error;
            }

            $values[$handle] = $handle === 'slug' && $parsed ? Str::slug((string) $parsed, '-', Site::get($current->locale())?->lang()) : $parsed;
        }

        [$processed, $errors] = $this->validateFields(
            $blueprint,
            $values,
            array_keys($requested),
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

        foreach (array_keys($requested) as $handle) {
            $after = $handle === 'slug' ? $values['slug'] : ($processed[$handle] ?? null);
            $before = $stored[$handle] ?? null;

            if (json_encode($before) === json_encode($after)) {
                continue;
            }

            $changes[$handle] = [
                'label' => (string) $blueprint->field($handle)->display(),
                'before' => $before,
                'after' => $handle === 'date' ? $values['date'] : $after,
                'stored' => $after,
            ];
        }

        if ($changes === []) {
            return 'Those fields already have those values, so there\'s nothing to change.';
        }

        return ['entry' => $current, 'changes' => $changes];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'entry' => $schema->string()->required()->description('The entry\'s id, slug, URL or exact title.'),
            'collection' => $schema->string()->description('Collection handle, if you know it.'),
            'fields' => $schema->array()->items($schema->object([
                'handle' => $schema->string()->required()->description('The field\'s handle, from describe_collection.'),
                'value' => $schema->string()->required()->description('The new value. Numbers and true/false as text; dates as 2026-12-31; several options separated by commas; empty to clear.'),
            ]))->required()->description('The fields to change.'),
        ];
    }
}
