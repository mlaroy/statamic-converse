<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\ActsAsStatamicUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * One entry's details and field values, if the user can view it.
 */
class GetEntry implements Tool
{
    use ActsAsStatamicUser;

    /** Field values are cut off past this many characters of JSON. */
    public const MAX_DATA_LENGTH = 6000;

    public function name(): string
    {
        return 'get_entry';
    }

    public function description(): Stringable|string
    {
        return 'Get one entry (by id, slug, URL or exact title): its status, links, who last changed it and its field values.';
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
            return $this->error("No entry matches [{$reference}] in the collections {$this->userName($user)} can view.");
        }

        $data = json_encode($entry->data()->except(['title', 'updated_by', 'updated_at'])->all(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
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
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'entry' => $schema->string()->required()->description('The entry\'s id, slug, URL or exact title.'),
            'collection' => $schema->string()->description('Collection handle, if you know it.'),
        ];
    }
}
