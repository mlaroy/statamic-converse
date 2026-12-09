<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Collection as CollectionContract;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;
use Statamic\Facades\Stache;
use Statamic\Support\Str;
use Stringable;

/**
 * Pro: creates one entry as a draft. Publishing is a separate approval
 * (publish_entries). Values are checked against the collection's blueprint
 * like the control panel's create form; the slug comes from the title the
 * way Statamic makes it; structured collections get the entry appended at
 * the top level, as the control panel does.
 */
class CreateEntry extends WriteTool
{
    use EditsFields;

    public function name(): string
    {
        return 'create_entry';
    }

    public function description(): Stringable|string
    {
        return 'Create a new entry in a collection, as a draft. Give its title and any field values (call describe_collection first to see the fields). To make it live, ask afterwards with publish_entries.';
    }

    protected function approvalReason(Request $request): string
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $title = trim((string) ($request['title'] ?? ''));
        $heading = "Create a draft entry \"{$title}\" in ".trim((string) ($request['collection'] ?? '')).':';

        if (! $user) {
            return $heading."\n\nNo one is signed in as a Statamic user for this chat, so this change can't run.";
        }

        $plan = $this->plan($user, $request);

        if (is_string($plan)) {
            return $heading."\n\nThis will be refused: {$plan}";
        }

        $lines = collect($plan['shown'])->map(fn ($value, $handle) => '• '.$this->fieldLabel($plan['collection'], $handle).": {$this->preview($value)}");

        return "Create a draft entry \"{$plan['title']}\" in {$plan['collection']->title()}".(Site::multiEnabled() ? " ({$plan['site']})" : '').":\n"
            .$lines->implode("\n")
            ."\n\nIt won't be on the website until someone publishes it.";
    }

    public function plannedChanges(Request $request): array
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $plan = $user ? $this->plan($user, $request) : 'nobody';

        if (is_string($plan)) {
            return [];
        }

        return [[
            'subject' => ['id' => null, 'title' => $plan['title'], 'collection' => $plan['collection']->handle(), 'site' => $plan['site']],
            'before' => [],
            'after' => $plan['shown'],
        ]];
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage().' Nothing was created.');
        }

        $plan = $this->plan($user, $request);

        if (is_string($plan)) {
            return $this->error($plan.' Nothing was created.');
        }

        /** @var CollectionContract $collection */
        $collection = $plan['collection'];
        $values = collect($plan['values']);

        $entry = Entry::make()
            ->id(Stache::generateId())
            ->collection($collection)
            ->locale($plan['site'])
            ->published(false);

        if ($plan['slug'] !== null) {
            $entry->slug($plan['slug']);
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

        if ($entry->revisionsEnabled()) {
            $entry->store(['message' => 'Created from the assistant', 'user' => $user]);
        } else {
            $entry->updateLastModified($user)->save();
        }

        return json_encode([
            'created' => $this->summarize($entry),
            'by' => $this->userName($user),
            'note' => 'Saved as a draft. Publish it with publish_entries when it\'s ready.',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Everything needed to create the entry, or why it can't be.
     *
     * @return array{collection: CollectionContract, site: string, title: string, slug: ?string, values: array<string, mixed>, shown: array<string, mixed>}|string
     */
    protected function plan(StatamicUser $user, Request $request): array|string
    {
        $reference = trim((string) ($request['collection'] ?? ''));
        $collection = Collection::findByHandle($reference)
            ?? Collection::all()->first(fn (CollectionContract $collection): bool => strcasecmp($collection->title(), $reference) === 0);

        if (! $collection || ! Gate::forUser($user)->allows('view', $collection)) {
            return "There's no collection [{$reference}] that {$this->userName($user)} can view.";
        }

        $site = trim((string) ($request['site'] ?? '')) ?: ($collection->sites()->contains(Site::default()->handle()) ? Site::default()->handle() : $collection->sites()->first());

        if (! $collection->sites()->contains($site)) {
            return "{$collection->title()} isn't used on the site [{$site}].";
        }

        if (! Gate::forUser($user)->allows('create', [EntryContract::class, $collection, Site::get($site)])) {
            return "{$this->userName($user)} doesn't have permission to create {$collection->title()} entries".(Site::multiEnabled() ? " on {$site}" : '').' in the control panel.';
        }

        $blueprint = $collection->entryBlueprint();
        $title = trim((string) ($request['title'] ?? ''));

        if ($title === '' && ! $collection->autoGeneratesTitles()) {
            return 'A new entry needs a title.';
        }

        $values = $collection->autoGeneratesTitles() ? [] : ['title' => $title];

        foreach ($this->requestedFields($request['fields'] ?? []) as $handle => $value) {
            if ($handle === 'title') {
                continue;
            }

            if ($refusal = $this->fieldRefusal($blueprint, $handle)) {
                return $refusal;
            }

            [$parsed, $error] = $this->parseValue($blueprint->field($handle), $value);

            if ($error) {
                return $error;
            }

            $values[$handle] = $parsed;
        }

        $slug = trim((string) ($request['slug'] ?? '')) ?: ($values['slug'] ?? null);
        $slug = $slug ? Str::slug($slug, '-', Site::get($site)?->lang()) : ($title !== '' ? Str::slug($title, '-', Site::get($site)?->lang()) : null);

        if ($collection->requiresSlugs() && ! $slug) {
            return 'A new entry needs a slug or a title to make one from.';
        }

        if ($slug !== null) {
            $values['slug'] = $slug;

            $taken = Entry::query()->where('collection', $collection->handle())->where('site', $site)->where('slug', $slug)->first();

            if ($taken) {
                return "There's already an entry with the slug \"{$slug}\" in {$collection->title()} (\"{$taken->get('title')}\"). Pick another title or slug.";
            }
        }

        [$processed, $errors] = $this->validateFields(
            $blueprint,
            $values,
            $blueprint->fields()->all()->keys()->all(),
            Entry::createRules($collection, Site::get($site)),
            ['collection' => $collection->handle(), 'site' => $site],
        );

        if ($errors !== []) {
            return 'Those values don\'t fit the '.$collection->title().' blueprint: '.implode(' ', $errors);
        }

        $shown = collect($values)->except('slug')->all() + ($slug ? ['slug' => $slug] : []);

        return [
            'collection' => $collection,
            'site' => $site,
            'title' => $title !== '' ? $title : '(generated title)',
            'slug' => $slug,
            'values' => collect($processed)->only(array_keys($values))->all(),
            'shown' => $shown,
        ];
    }

    protected function fieldLabel(CollectionContract $collection, string $handle): string
    {
        return (string) ($collection->entryBlueprint()?->field($handle)?->display() ?? $handle);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'collection' => $schema->string()->required()->description('The collection\'s handle or title.'),
            'title' => $schema->string()->required()->description('The new entry\'s title.'),
            'fields' => $schema->array()->items($schema->object([
                'handle' => $schema->string()->required()->description('The field\'s handle, from describe_collection.'),
                'value' => $schema->string()->required()->description('The value. Numbers and true/false as text; dates as 2026-12-31; several options separated by commas.'),
            ]))->description('Other field values to set.'),
            'slug' => $schema->string()->description('Only if the person asked for a particular slug; otherwise it\'s made from the title.'),
            'site' => $schema->string()->description('On a multisite, the site handle. Defaults to the main site.'),
        ];
    }
}
