<?php

namespace Cascadia\StatamicConverse\Http\Controllers;

use Cascadia\StatamicConverse\ChangeLog\ChangeLog;
use Cascadia\StatamicConverse\ChangeLog\ChangeRecord;
use Cascadia\StatamicConverse\Permissions;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\Contracts\Assets\Asset as AssetContract;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Globals\Variables;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;
use Statamic\Facades\Term;
use Statamic\Facades\User;

/**
 * Pro: CP > Tools > Assistant > Change log. Every change the assistant
 * asked to make, newest first, filtered by user, channel and outcome.
 * People with "view converse changes" see everyone's; everyone else who
 * can use the assistant sees only their own.
 */
class ChangeLogController
{
    use EditsFields;

    public const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        abort_unless(ChangeLog::enabled(), 404);

        $user = User::current();
        abort_unless(Permissions::canUseAssistant($user), 403);

        // "view converse changes" (and super users) see everyone's changes;
        // everyone else who can use the assistant sees their own.
        $everyone = Permissions::canViewChanges($user);

        $filters = [
            'user' => $everyone ? $this->filter($request, 'user') : null,
            'channel' => $this->filter($request, 'channel'),
            'outcome' => $this->filter($request, 'outcome'),
        ];

        $page = ChangeRecord::query()
            ->unless($everyone, fn ($query) => $query->involving((string) $user->id()))
            ->when($filters['user'], fn ($query, $user) => $query->involving($user))
            ->when($filters['channel'], fn ($query, $channel) => $query->where('channel', $channel))
            ->when($filters['outcome'], fn ($query, $outcome) => $query->where('outcome', $outcome))
            ->latest('id')
            ->simplePaginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('statamic-converse::ChangeLog', [
            'title' => __('Change log'),
            'assistantUrl' => cp_route('converse.assistant'),
            'indexUrl' => cp_route('converse.changes'),
            'filters' => $filters,
            'everyone' => $everyone,
            'userOptions' => $everyone ? $this->userOptions() : [],
            'channelOptions' => ChangeRecord::query()->whereNotNull('channel')->distinct()->orderBy('channel')->pluck('channel')
                ->map(fn (string $channel): array => ['value' => $channel, 'label' => $this->channel($channel)])->values()->all(),
            'outcomeOptions' => [
                ['value' => ChangeRecord::APPROVED, 'label' => __('Approved')],
                ['value' => ChangeRecord::REJECTED, 'label' => __('Rejected')],
                ['value' => ChangeRecord::PENDING, 'label' => __('Waiting or not answered')],
            ],
            'records' => collect($page->items())->map(fn (ChangeRecord $record): array => $this->present($record, $user))->values()->all(),
            'previousUrl' => $page->previousPageUrl(),
            'nextUrl' => $page->nextPageUrl(),
        ]);
    }

    protected function filter(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Everyone who asked for or decided on a change, by name where known.
     *
     * @return list<array{value: string, label: string}>
     */
    protected function userOptions(): array
    {
        $people = ChangeRecord::query()->whereNotNull('requested_by')->distinct()->get(['requested_by', 'requested_by_name'])
            ->map(fn (ChangeRecord $record): array => [$record->requested_by, $record->requested_by_name])
            ->concat(ChangeRecord::query()->whereNotNull('decided_by')->distinct()->get(['decided_by', 'decided_by_name'])
                ->map(fn (ChangeRecord $record): array => [$record->decided_by, $record->decided_by_name]))
            ->sortByDesc(fn (array $person): bool => filled($person[1]));

        return $people
            ->unique(0)
            ->map(fn (array $person): array => ['value' => (string) $person[0], 'label' => (string) ($person[1] ?: $person[0])])
            ->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(ChangeRecord $record, StatamicUser $viewer): array
    {
        // Someone else's change: values (and titles) only for content the
        // viewer can see themselves. Their own requests they saw anyway.
        $own = (string) $record->requested_by === (string) $viewer->id();
        $entries = $this->entries(collect($record->entries ?? []), $own ? null : $viewer);
        $hidden = collect($entries)->contains('hidden', true);

        return [
            'id' => $record->id,
            'tool' => Str::headline($record->tool),
            'channel' => $record->channel ? $this->channel($record->channel) : null,
            'outcome' => $this->outcome($record),
            'requestedBy' => $record->requested_by_name ?: $record->requested_by,
            'decidedBy' => $record->decided_by_name ?: $record->decided_by,
            'summary' => $hidden ? __("Part of this change is about content you can't view, so its details are hidden.") : $record->summary,
            'error' => $hidden && filled($record->error) ? __("The change didn't go through. The details are about content you can't view.") : $record->error,
            'planned' => $record->outcome !== ChangeRecord::APPROVED,
            'entries' => $entries,
            'createdAt' => $record->created_at?->toIso8601String(),
            'decidedAt' => $record->decided_at?->toIso8601String(),
        ];
    }

    /**
     * Pending calls stop being answerable once Converse's approval expires.
     */
    protected function outcome(ChangeRecord $record): string
    {
        if ($record->outcome !== ChangeRecord::PENDING) {
            return $record->outcome;
        }

        $expires = $record->created_at?->copy()->addSeconds(max(1, (int) config('converse.turns.approval_ttl', 3600)));

        return $expires && $expires->isPast() ? 'unanswered' : ChangeRecord::PENDING;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    protected function entries(Collection $entries, ?StatamicUser $viewer = null): array
    {
        return $entries->map(function (array $entry) use ($viewer): array {
            $current = $entry['id'] ? rescue(fn () => $this->findSubject((string) $entry['id']), null, report: false) : null;
            $before = (array) ($entry['before'] ?? []);
            $after = (array) ($entry['after'] ?? []);

            if ($viewer && ! $this->canView($viewer, $current, $entry)) {
                return [
                    'title' => __("{$this->kind((string) ($entry['id'] ?? ''))} you can't view"),
                    'collection' => null,
                    'site' => null,
                    'editUrl' => null,
                    'workingCopy' => false,
                    'hidden' => true,
                    'changes' => [],
                ];
            }

            return [
                'hidden' => false,
                'title' => (string) ($entry['title'] ?? ''),
                'collection' => $entry['collection'] ?? null,
                'site' => $entry['site'] ?? null,
                'editUrl' => $current?->editUrl(),
                'workingCopy' => ($entry['saved_as'] ?? null) === 'working_copy',
                'changes' => collect(array_keys($before + $after))->map(fn ($field): array => [
                    'field' => (string) $field,
                    'before' => array_key_exists($field, $before) ? $this->display($field, $before[$field], $current) : null,
                    'after' => array_key_exists($field, $after) ? $this->display($field, $after[$field], $current) : null,
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /**
     * Whether the viewer could see this content in the control panel. Rows
     * whose content is gone (or never had an id, like a create that didn't
     * run) only show to people who can view the whole collection.
     *
     * @param  array<string, mixed>  $entry
     */
    protected function canView(StatamicUser $viewer, mixed $subject, array $entry): bool
    {
        if ($viewer->isSuper()) {
            return true;
        }

        $gate = Gate::forUser($viewer);

        return match (true) {
            $subject instanceof EntryContract, $subject instanceof AssetContract, $subject instanceof TermContract => $gate->allows('view', $subject),
            // The set's own "edit" is for configuring it; its values follow "edit {handle} globals".
            $subject instanceof Variables => $gate->allows('edit', $subject) && (! Site::multiEnabled() || $viewer->can('access '.$subject->locale().' site')),
            $subject === null && filled($entry['collection'] ?? null) && ! str_contains((string) ($entry['id'] ?? ''), '::') && ! str_starts_with((string) ($entry['id'] ?? ''), 'globals:') => $viewer->hasPermission('view '.$entry['collection'].' entries'),
            default => false,
        };
    }

    /**
     * "An entry", "A global set"... for a row the viewer can't see.
     */
    protected function kind(string $id): string
    {
        return match (true) {
            str_starts_with($id, 'globals:') => 'A global set',
            str_contains($id, '::') && AssetContainer::find(strstr($id, '::', true)) => 'An asset',
            str_contains($id, '::') => 'A term',
            default => 'An entry',
        };
    }

    /**
     * Whatever a record's row is about, for its edit link: an entry, a term
     * ("tags::slug") or a global set's site ("globals:handle:site").
     */
    protected function findSubject(string $id): mixed
    {
        if (str_starts_with($id, 'globals:')) {
            [, $handle, $site] = array_pad(explode(':', $id, 3), 3, null);

            return GlobalSet::findByHandle((string) $handle)?->in((string) $site);
        }

        if ($entry = Entry::find($id)) {
            return $entry;
        }

        if (str_contains($id, '::') && AssetContainer::find(strstr($id, '::', true))) {
            return Asset::find($id);
        }

        return str_contains($id, '::') ? Term::find($id) : null;
    }

    protected function display(string $field, mixed $value, mixed $subject = null): string
    {
        // Options and terms read as people know them: labels and titles.
        $definition = rescue(fn () => is_object($subject) && method_exists($subject, 'blueprint') ? $subject->blueprint()?->field($field) : null, null, report: false);

        if ($definition && in_array($definition->type(), ['select', 'radio', 'button_group', 'checkboxes', 'terms'], true) && $value !== null && $value !== '' && $value !== []) {
            return $this->describeValue($definition, $value);
        }

        return match (true) {
            $field === 'published' && is_bool($value) => $value ? 'published' : 'draft',
            $value === null || $value === '' || $value === [] => '(empty)',
            is_bool($value) => $value ? 'yes' : 'no',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        };
    }

    protected function channel(string $connection): string
    {
        if ($connection === config('statamic-converse.connection')) {
            return __('Control panel');
        }

        $driver = (string) (config("converse.connections.{$connection}.driver") ?? $connection);

        return Str::headline($driver).(strcasecmp($driver, $connection) === 0 ? '' : " ({$connection})");
    }
}
