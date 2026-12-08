<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\ActsAsStatamicUser;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Entry;
use Statamic\Facades\Search;
use Stringable;

/**
 * Finds entries by title or slug (or through a configured search index),
 * only in collections the user can view.
 */
class SearchEntries implements Tool
{
    use ActsAsStatamicUser;

    public const MAX_RESULTS = 25;

    public function name(): string
    {
        return 'search_entries';
    }

    public function description(): Stringable|string
    {
        return 'Search the site\'s entries by title or slug (or their content, when a search index is set up). Only covers collections the person can view in the control panel. Leave the query empty to list the newest entries.';
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage());
        }

        $collections = $this->viewableCollections($user)->map->handle();
        $wanted = trim((string) ($request['collection'] ?? ''));

        if ($wanted !== '') {
            if (! $collections->contains($wanted)) {
                return $this->error("There's no collection [{$wanted}] that {$this->userName($user)} can view.");
            }

            $collections = collect([$wanted]);
        }

        if ($collections->isEmpty()) {
            return $this->error("{$this->userName($user)} can't view any collections.");
        }

        $query = mb_strtolower(trim((string) ($request['query'] ?? '')));
        $status = (string) ($request['status'] ?? 'any');
        $limit = max(1, min(self::MAX_RESULTS, (int) ($request['limit'] ?? 10)));

        $entries = $this->candidates($user, $collections->values()->all(), $query)
            ->filter(fn (EntryContract $entry): bool => match ($status) {
                'published' => $entry->published(),
                'draft' => ! $entry->published(),
                default => true,
            })
            ->when($this->usesIndex($query) === false, fn ($entries) => $entries
                ->sortByDesc(fn (EntryContract $entry) => $entry->lastModified()?->timestamp ?? 0))
            ->values();

        return json_encode([
            'total' => $entries->count(),
            'entries' => $entries->take($limit)->map(fn (EntryContract $entry) => $this->summarize($entry))->all(),
            'collections_searched' => $collections->values()->all(),
            'searched_with' => $this->usesIndex($query) ? 'search index: '.config('statamic-converse.search_index') : 'titles and slugs',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Entries the user can view that match the query in the given
     * collections. Uses the search index from
     * config('statamic-converse.search_index') for text queries (best match
     * first), otherwise matches titles and slugs. Each entry also goes through
     * Statamic's entry policy, which covers sites on multisite.
     *
     * @param  array<int, string>  $collections
     * @return Collection<int, EntryContract>
     */
    protected function candidates(StatamicUser $user, array $collections, string $query)
    {
        $canView = fn (EntryContract $entry): bool => Gate::forUser($user)->allows('view', $entry);

        if ($this->usesIndex($query)) {
            return Search::index(config('statamic-converse.search_index'))
                ->ensureExists()
                ->search($query)
                ->get()
                ->map(fn ($result) => $result->getSearchable())
                ->filter(fn ($item): bool => $item instanceof EntryContract
                    && in_array($item->collectionHandle(), $collections, true)
                    && $canView($item))
                ->values();
        }

        return Entry::query()
            ->whereIn('collection', $collections)
            ->get()
            ->filter(fn (EntryContract $entry): bool => ($query === ''
                || str_contains(mb_strtolower((string) $entry->get('title')), $query)
                || str_contains((string) $entry->slug(), $query))
                && $canView($entry));
    }

    protected function usesIndex(string $query): bool
    {
        $index = config('statamic-converse.search_index');

        return $query !== '' && filled($index) && Search::indexes()->has($index);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Words from the title, or part of the slug. Empty lists the newest entries.'),
            'collection' => $schema->string()->description('Only this collection handle, e.g. "pages" or "blog".'),
            'status' => $schema->string()->enum(['any', 'published', 'draft'])->description('Defaults to any.'),
            'limit' => $schema->integer()->min(1)->max(self::MAX_RESULTS)->description('How many to return. Defaults to 10.'),
        ];
    }
}
