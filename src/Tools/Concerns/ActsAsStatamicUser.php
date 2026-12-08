<?php

namespace Cascadia\StatamicConverse\Tools\Concerns;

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
     * An entry the user can view, by id, slug, URL or exact title.
     */
    protected function findEntry(StatamicUser $user, string $reference, ?string $collection = null): ?EntryContract
    {
        $reference = trim($reference);

        if ($reference === '') {
            return null;
        }

        $handles = $this->viewableCollections($user)->map->handle();

        if ($collection !== null && $collection !== '') {
            $handles = $handles->intersect([$collection]);
        }

        if ($handles->isEmpty()) {
            return null;
        }

        $byId = Entry::find($reference);

        if ($byId && $handles->contains($byId->collectionHandle())) {
            return Gate::forUser($user)->allows('view', $byId) ? $byId : null;
        }

        $path = parse_url($reference, PHP_URL_PATH) ?: $reference;
        $slug = trim(basename($path), '/');
        $uri = '/'.trim($path, '/');

        $entry = Entry::query()
            ->whereIn('collection', $handles->values()->all())
            ->get()
            ->first(fn (EntryContract $entry): bool => $entry->slug() === $slug
                || $entry->uri() === $uri
                || strcasecmp((string) $entry->get('title'), $reference) === 0);

        return $entry && Gate::forUser($user)->allows('view', $entry) ? $entry : null;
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

    protected function userName(StatamicUser $user): string
    {
        return (string) ($user->name() ?: $user->email() ?: $user->id());
    }

    /**
     * A JSON error the bot can pass on.
     */
    protected function error(string $message): string
    {
        return json_encode(['error' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
