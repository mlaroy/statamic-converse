<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\BardContent;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\ActsAsStatamicUser;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Cascadia\StatamicConverse\Tools\Concerns\HandlesTerms;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Entries\Collection as CollectionContract;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Fields\Field;
use Stringable;

/**
 * Pro: what a collection's entries are made of, so the model can fill in
 * create_entry and update_entry_fields properly: each field's handle,
 * type, whether it's required, its options, and whether the assistant can
 * set it.
 */
class DescribeCollection implements Tool
{
    use ActsAsStatamicUser;
    use EditsFields;
    use HandlesTerms;
    use ProOnly;

    public function name(): string
    {
        return 'describe_collection';
    }

    public function description(): Stringable|string
    {
        return 'Describe a collection\'s fields (handle, type, required, options as value => label, and whether you can set them; a terms field can be set with tag_entries or as a column in a CSV import), its taxonomies and sites. Call this before create_entry or update_entry_fields. Blueprints can change at any time, so call it again rather than relying on an earlier answer, and before telling anyone a field doesn\'t exist.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($pro = $this->proRefusal()) {
            return json_encode(['error' => $pro]);
        }

        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage());
        }

        $reference = trim((string) ($request['collection'] ?? ''));
        $collection = $this->viewableCollections($user)->first(fn (CollectionContract $collection): bool => $collection->handle() === $reference
            || strcasecmp($collection->title(), $reference) === 0);

        if (! $collection) {
            return $this->error("There's no collection [{$reference}] that {$this->userName($user)} can view.");
        }

        $blueprint = $collection->entryBlueprint();

        return json_encode([
            'handle' => $collection->handle(),
            'title' => $collection->title(),
            'can_create' => Gate::forUser($user)->allows('create', [EntryContract::class, $collection]),
            'dated' => $collection->dated(),
            'structured' => $collection->hasStructure(),
            'title_is_generated' => $collection->autoGeneratesTitles(),
            'uses_revisions' => $collection->revisionsEnabled(),
            'sites' => $collection->sites()->values()->all(),
            'taxonomies' => $collection->taxonomies()->map(fn ($taxonomy) => ['handle' => $taxonomy->handle(), 'title' => $taxonomy->title()])->values()->all(),
            'fields' => $blueprint?->fields()->all()
                ->reject(fn (Field $field): bool => $field->visibility() === 'hidden')
                ->map(fn (Field $field): array => array_filter([
                    'handle' => $field->handle(),
                    'display' => $field->display(),
                    'type' => $field->type(),
                    'required' => $field->isRequired(),
                    'options' => in_array($field->type(), ['select', 'radio', 'button_group', 'checkboxes'], true) ? $this->optionLabels($field) : null,
                    'taxonomies' => $field->type() === 'terms' ? $this->fieldTaxonomies($field) : null,
                    'formatting' => $field->type() === 'bard' ? BardContent::buttons($field) : null,
                    'has_sets' => $field->type() === 'bard' && $field->get('sets') ? true : null,
                    'container' => $field->type() === 'assets' ? $this->assetContainerFor($field)?->handle() : null,
                    'folder' => $field->type() === 'assets' ? ($field->get('folder') ?: null) : null,
                    'max_files' => $field->type() === 'assets' && $field->get('max_files') ? (int) $field->get('max_files') : null,
                    'instructions' => $field->get('instructions'),
                    'assistant_can_set' => $field->type() === 'terms' ? 'with tag_entries, or as a CSV import column' : $this->fieldRefusal($blueprint, $field->handle()) === null,
                ], fn ($value) => $value !== null && $value !== ''))
                ->values()
                ->all() ?? [],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'collection' => $schema->string()->required()->description('The collection\'s handle or title.'),
        ];
    }
}
