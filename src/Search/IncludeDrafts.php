<?php

namespace Cascadia\StatamicConverse\Search;

/**
 * A search index filter that keeps drafts. Statamic's indexes skip
 * unpublished entries by default; editors asking the assistant usually want
 * drafts too. Use it as the index's filter:
 *
 *     'filter' => \Cascadia\StatamicConverse\Search\IncludeDrafts::class,
 *
 * It's a class (not a closure), so config:cache still works. Results stay
 * limited to collections the person can view, and search_entries can still
 * narrow to published or draft.
 */
class IncludeDrafts
{
    public function handle($item): bool
    {
        return true;
    }
}
