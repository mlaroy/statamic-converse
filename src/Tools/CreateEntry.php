<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Support\ChatFiles;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\ThreadContext;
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
    use ProOnly;

    public function name(): string
    {
        return 'create_entry';
    }

    public function description(): Stringable|string
    {
        return 'Create a new entry in a collection, as a draft. Give its title and any field values (call describe_collection first to see the fields). Rich text (Bard) is written as Markdown; assets are existing files by path (see search_assets). To make it live, ask afterwards with publish_entries. When the values come from a file the person attached (a PDF read with inspect_pdf), set from_file to its id, use only values that are in the file, and list the fields it doesn\'t give in not_in_file instead of guessing them.';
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

        $blueprint = $plan['collection']->entryBlueprint();
        $lines = collect($plan['shown'])
            ->map(fn ($value, $handle) => '• '.$this->fieldLabel($plan['collection'], $handle).': '.(($field = $blueprint->field($handle)) ? $this->describeNewValue($field, $value) : $this->preview($value)))
            ->concat(collect($plan['alts'])->map(fn (array $alt): string => "• Alt text on {$alt['asset']->basename()}: {$this->newAlt($alt['alt'])}"));

        $source = $plan['source'] === null ? '' : "\n\nFilled from {$plan['source']}: ".collect(array_keys($plan['shown']))->reject(fn ($handle) => $handle === 'slug')->map(fn ($handle) => $this->fieldLabel($plan['collection'], $handle))->implode(', ').'.'
            .($plan['missing'] !== [] ? ' Not in the file, so left empty: '.implode(', ', $plan['missing']).'.' : '');

        return "Create a draft entry \"{$plan['title']}\" in {$plan['collection']->title()}".(Site::multiEnabled() ? " ({$plan['site']})" : '').($plan['source'] !== null ? " from {$plan['source']}" : '').":\n"
            .$lines->implode("\n")
            .$source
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
        if ($pro = $this->proRefusal()) {
            return json_encode(['error' => $pro]);
        }

        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage().' Nothing was created.');
        }

        $plan = $this->plan($user, $request);

        if ($problem = $this->approvedPlanProblem($request, $plan)) {
            $this->forgetPlan($plan);

            return $this->error($problem);
        }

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

        $this->saveAlts($plan['alts']);

        return json_encode([
            'created' => $this->summarize($entry),
            'from_file' => $plan['source'],
            'by' => $this->userName($user),
            'note' => 'Saved as a draft. Publish it with publish_entries when it\'s ready.',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Everything needed to create the entry, or why it can't be.
     *
     * @return array{alts: array<string, mixed>, collection: CollectionContract, site: string, title: string, slug: ?string, values: array<string, mixed>, shown: array<string, mixed>}|string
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

        $options = $this->requestedOptions($request['fields'] ?? []);
        $alts = [];

        foreach ($this->requestedFields($request['fields'] ?? []) as $handle => $value) {
            if ($handle === 'title') {
                continue;
            }

            if ($refusal = $this->fieldRefusal($blueprint, $handle)) {
                return $refusal;
            }

            $field = $blueprint->field($handle);
            [$parsed, $error, $added] = $this->parseFieldValue($field, $value, $user, 'replace');

            if ($error) {
                return $error;
            }

            [$fieldAlts, $error] = $this->plannedAlts($field, $added, $options[$handle]['alt'] ?? null, $user);

            if ($error) {
                return $error;
            }

            $alts += $fieldAlts;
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
                $which = Gate::forUser($user)->allows('view', $taken) ? " (\"{$taken->get('title')}\")" : '';

                return "There's already an entry with the slug \"{$slug}\" in {$collection->title()}{$which}. Pick another title or slug.";
            }
        }

        $values = $this->withDefaultDate($blueprint, $collection, $values);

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

        // Where the values came from, when the person attached a file.
        $source = null;

        if (filled($request['from_file'] ?? null)) {
            $file = ChatFiles::find(Container::getInstance()->make(ThreadContext::class)->thread(), (string) $request['from_file']);

            if (! $file) {
                return ChatFiles::notFound(Container::getInstance()->make(ThreadContext::class)->thread(), (string) $request['from_file']);
            }

            $source = (string) ($file->name() ?: basename((string) $file->path()));
        }

        $missing = collect((array) ($request['not_in_file'] ?? []))
            ->map(fn ($handle) => trim((string) $handle))
            ->filter()
            // A field that was filled (or the slug, made from the title) isn't missing.
            ->reject(fn ($handle) => array_key_exists($handle, $shown) || $handle === 'slug')
            ->map(fn ($handle) => $blueprint->field($handle)?->display() ?? $handle)
            ->unique()
            ->values()
            ->all();

        return [
            'alts' => $alts,
            'collection' => $collection,
            'site' => $site,
            'title' => $title !== '' ? $title : '(generated title)',
            'slug' => $slug,
            'values' => collect($processed)->only(array_keys($values))->all(),
            'shown' => $shown,
            'source' => $source,
            'missing' => $source === null ? [] : $missing,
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
                'value' => $schema->string()->required()->description('The value. Numbers and true/false as text; dates as 2026-12-31; several options separated by commas; Bard as Markdown; assets as paths separated by commas.'),
                'alt' => $schema->string()->description('Assets only: alt text for the files.'),
            ]))->description('Other field values to set.'),
            'slug' => $schema->string()->description('Only if the person asked for a particular slug; otherwise it\'s made from the title.'),
            'site' => $schema->string()->description('On a multisite, the site handle. Defaults to the main site.'),
            'from_file' => $schema->string()->description('When the values come from a file attached in this chat (a PDF), its id from list_chat_files.'),
            'not_in_file' => $schema->array()->items($schema->string())->description('With from_file: handles of fields the file doesn\'t give, left empty rather than guessed.'),
        ];
    }
}
