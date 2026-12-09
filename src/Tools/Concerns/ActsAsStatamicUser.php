<?php

namespace Cascadia\StatamicConverse\Tools\Concerns;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Cascadia\StatamicConverse\Permissions;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Illuminate\Container\Container;
use Illuminate\Support\Collection as LaravelCollection;
use Illuminate\Support\Facades\Gate;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Collection as CollectionContract;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * For any tool that reads or changes content on someone's behalf: who is
 * asking, and what they may see. Reads are limited to the collections the
 * user could open in the control panel.
 */
trait ActsAsStatamicUser
{
    /**
     * The Statamic user behind this conversation turn.
     *
     * @throws CannotActException
     */
    protected function actingUser(): StatamicUser
    {
        $user = Container::getInstance()->make(ActingUser::class)->resolve();

        if (! Permissions::canUseAssistant($user)) {
            throw new CannotActException("{$this->userName($user)} doesn't have the \"".Permissions::USE_ASSISTANT.'" permission.');
        }

        return $user;
    }

    /**
     * Collections the user can view entries in ("view {collection} entries").
     *
     * @return LaravelCollection<int, CollectionContract>
     */
    protected function viewableCollections(StatamicUser $user): LaravelCollection
    {
        return Collection::all()
            ->filter(fn (CollectionContract $collection): bool => Gate::forUser($user)->allows('view', $collection))
            ->values();
    }

    /**
     * An entry the user can view, by id, slug, URL or exact title. Null when
     * nothing matches, or when more than one entry does (see missingEntry()).
     */
    protected function findEntry(StatamicUser $user, string $reference, ?string $collection = null): ?EntryContract
    {
        $matches = $this->matchingEntries($user, $reference, $collection);

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * Every entry the user can view that the reference could mean. An id
     * matches one entry; a slug, URL or title can match several across
     * collections and sites.
     *
     * @return LaravelCollection<int, EntryContract>
     */
    protected function matchingEntries(StatamicUser $user, string $reference, ?string $collection = null): LaravelCollection
    {
        $reference = trim($reference);

        if ($reference === '') {
            return collect();
        }

        $handles = $this->viewableCollections($user)->map->handle();

        if ($collection !== null && $collection !== '') {
            $handles = $handles->intersect([$collection]);
        }

        if ($handles->isEmpty()) {
            return collect();
        }

        $canView = fn (EntryContract $entry): bool => Gate::forUser($user)->allows('view', $entry);

        // Pro's change record notes each match as found, for its "before" values.
        $seen = function (LaravelCollection $entries): LaravelCollection {
            $recorder = Container::getInstance()->make(ChangeRecorder::class);

            return $entries->each(fn (EntryContract $entry) => $recorder->seen($entry));
        };

        $byId = Entry::find($reference);

        if ($byId && $handles->contains($byId->collectionHandle())) {
            return $seen(collect([$byId])->filter($canView)->values());
        }

        $path = parse_url($reference, PHP_URL_PATH) ?: $reference;
        $slug = trim(basename($path), '/');
        $uri = '/'.trim($path, '/');

        return $seen(Entry::query()
            ->whereIn('collection', $handles->values()->all())
            ->get()
            ->filter(fn (EntryContract $entry): bool => $entry->slug() === $slug
                || $entry->uri() === $uri
                || strcasecmp((string) $entry->get('title'), $reference) === 0)
            ->filter($canView)
            ->values());
    }

    /**
     * Why findEntry() found nothing: no match, or several (listed with their
     * ids so the bot can ask again by id).
     */
    protected function missingEntry(StatamicUser $user, string $reference, ?string $collection = null): string
    {
        $matches = $this->matchingEntries($user, $reference, $collection);

        if ($matches->count() > 1) {
            $list = $matches->take(10)->map(fn (EntryContract $entry): string => $this->label($entry).' id '.$entry->id())->implode('; ');

            return "[{$reference}] matches {$matches->count()} entries ({$list}). Use the entry's id instead.";
        }

        return "No entry matches [{$reference}] in the collections {$this->userName($user)} can view.";
    }

    /**
     * An entry's title with its collection, and its site on multisite:
     * "About [pages]" or "About [pages, fr]".
     */
    protected function label(EntryContract $entry): string
    {
        $where = Site::multiEnabled()
            ? $entry->collectionHandle().', '.$entry->locale()
            : $entry->collectionHandle();

        return ($entry->get('title') ?? $entry->slug())." [{$where}]";
    }

    /**
     * @return array{id: string, title: string, collection: string, status: string, url: ?string, edit_url: string}
     */
    protected function summarize(EntryContract $entry): array
    {
        return [
            'id' => (string) $entry->id(),
            'title' => (string) $entry->get('title'),
            'collection' => $entry->collectionHandle(),
            'status' => $entry->status(),
            'url' => $entry->published() && $entry->url() ? url($entry->url()) : null,
            'edit_url' => $entry->editUrl(),
        ];
    }

    /**
     * The user's name for messages the bot passes on. Never their email:
     * these can end up in shared chats.
     */
    protected function userName(StatamicUser $user): string
    {
        return (string) ($user->name() ?: 'user '.$user->id());
    }

    /**
     * A JSON error the bot can pass on.
     */
    protected function error(string $message): string
    {
        return json_encode(['error' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
