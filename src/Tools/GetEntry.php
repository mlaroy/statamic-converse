<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\BardContent;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\ActsAsStatamicUser;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Fields\Field;
use Stringable;

/**
 * One entry's details and field values, if the user can view it. Fields
 * hidden in the blueprint, updated_by and updated_at are left out.
 */
class GetEntry implements Tool
{
    use ActsAsStatamicUser;
    use EditsFields;

    /** Field values are cut off past this many characters of JSON. */
    public const MAX_DATA_LENGTH = 6000;

    public function name(): string
    {
        return 'get_entry';
    }

    public function description(): Stringable|string
    {
        return 'Get one entry (by id, slug, URL or exact title): its status, links, who last changed it, its field values, and every field its blueprint has (empty ones included), with whether you can set each one.';
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage());
        }

        $reference = (string) ($request['entry'] ?? '');
        $entry = $this->findEntry($user, $reference, $request['collection'] ?? null);

        if (! $entry) {
            return $this->error($this->missingEntry($user, $reference, $request['collection'] ?? null));
        }

        $data = json_encode($this->readableData($entry), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $truncated = mb_strlen($data) > self::MAX_DATA_LENGTH;

        return json_encode([
            ...$this->summarize($entry),
            'slug' => $entry->slug(),
            'site' => $entry->locale(),
            'blueprint' => $entry->blueprint()?->handle(),
            'date' => $entry->hasDate() ? $entry->date()?->toIso8601String() : null,
            'last_modified' => $entry->lastModified()?->toIso8601String(),
            'last_modified_by' => $entry->lastModifiedBy()?->name(),
            'uses_revisions' => $entry->revisionsEnabled(),
            'data' => $truncated ? mb_substr($data, 0, self::MAX_DATA_LENGTH).'…' : json_decode($data, true),
            'data_truncated' => $truncated,
            'fields' => $this->blueprintFields($entry),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The entry's values. On Pro, rich text (Bard) comes as readable text
     * that shows each set in place with its type, name and values; free
     * sites get the stored value, as before.
     *
     * @return array<string, mixed>
     */
    protected function readableData(EntryContract $entry): array
    {
        $blueprint = $entry->blueprint();
        $readable = ContentTools::enabled();

        return $entry->data()
            ->except(['title', 'updated_by', 'updated_at', ...$this->hiddenFields($entry)])
            ->map(function ($value, $handle) use ($blueprint, $readable) {
                $field = $blueprint?->field($handle);

                return $readable && $field && $field->type() === 'bard' && (is_array($value) || is_string($value))
                    ? BardContent::readable($value, $field)
                    : $value;
            })
            ->all();
    }

    /**
     * Every field in the entry's blueprint, empty or not, so a field with no
     * value yet isn't mistaken for one that doesn't exist.
     *
     * @return list<array{handle: string, type: string, empty: bool, assistant_can_set: bool|string}>
     */
    protected function blueprintFields(EntryContract $entry): array
    {
        $blueprint = $entry->blueprint();

        return $blueprint?->fields()->all()
            ->reject(fn (Field $field): bool => $field->visibility() === 'hidden' || in_array($field->handle(), ['updated_by', 'updated_at'], true))
            ->map(fn (Field $field): array => [
                'handle' => $field->handle(),
                'type' => $field->type(),
                'empty' => blank(match ($field->handle()) {
                    'slug' => $entry->slug(),
                    'date' => $entry->hasDate() ? $entry->date() : $entry->get('date'),
                    default => $entry->get($field->handle()),
                }),
                'assistant_can_set' => match (true) {
                    $field->type() === 'terms' => 'with tag_entries, or as a CSV import column',
                    default => $this->fieldRefusal($blueprint, $field->handle()) === null,
                },
            ])
            ->values()
            ->all() ?? [];
    }

    /**
     * Fields the blueprint hides from the publish form (visibility "hidden").
     *
     * @return array<int, string>
     */
    protected function hiddenFields(EntryContract $entry): array
    {
        return $entry->blueprint()?->fields()->all()
            ->filter(fn (Field $field): bool => $field->visibility() === 'hidden')
            ->keys()
            ->all() ?? [];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'entry' => $schema->string()->required()->description('The entry\'s id, slug, URL or exact title.'),
            'collection' => $schema->string()->description('Collection handle, if you know it.'),
        ];
    }
}
