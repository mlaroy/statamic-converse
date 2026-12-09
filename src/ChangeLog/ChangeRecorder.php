<?php

namespace Cascadia\StatamicConverse\ChangeLog;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\BardContent;
use Cascadia\StatamicConverse\Tools\Concerns\WritesAsStatamicUser;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Carbon;
use Laravel\Ai\Approvals\PendingApproval;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Events\InvokingTool;
use Laravel\Ai\Events\ToolApprovalRequested;
use Laravel\Ai\Events\ToolApprovalResolved;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Laravel\Ai\Responses\Data\ToolResult;
use Laravel\Ai\Tools\Request;
use Laravel\Ai\Tools\ToolNameResolver;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Events\EntrySaving;
use Throwable;

/**
 * Pro: writes the change record. It listens to the Laravel AI SDK's tool
 * events, so every write tool (anything using WritesAsStatamicUser,
 * including WriteTool subclasses from sites and tool packs) is recorded
 * without any code in the tool itself:
 *
 * 1. ToolApprovalRequested (the asker's turn): a "pending" record with who
 *    asked, the channel, the approval card's text, and the entries the
 *    tool plans to change (WriteTool::plannedChanges()).
 * 2. InvokingTool ... ToolInvoked (the approver's turn, only after an
 *    approval): every entry saved in between is captured with its before
 *    and after values, and the record becomes "approved".
 * 3. ToolApprovalResolved: rejected calls become "rejected", with who
 *    rejected them; nothing changed, so the planned entries stay.
 *
 * Recording never gets in the way of the chat: failures are reported and
 * the tool carries on.
 */
class ChangeRecorder
{
    /** Values longer than this (as JSON) are noted rather than kept. */
    public const MAX_VALUE_LENGTH = 10000;

    /** Attributes that change on every save and say nothing about the change. */
    protected const IGNORED = ['updated_by', 'updated_at', 'path'];

    /**
     * Write tool calls running right now, innermost last.
     *
     * @var array<string, array{tool: string, arguments: array<string, mixed>, entries: array<string, array<string, mixed>>, seen: array<string, array<string, mixed>>}>
     */
    protected array $running = [];

    public function __construct(protected Container $container) {}

    /**
     * Forget tool calls left running (a job that died part way). Each
     * Converse job on a queue worker starts clean (FreshStatamic).
     */
    public function reset(): void
    {
        $this->running = [];
    }

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            ToolApprovalRequested::class => 'requested',
            InvokingTool::class => 'invoking',
            EntrySaving::class => 'saving',
            ToolInvoked::class => 'invoked',
            ToolFailed::class => 'failed',
            ToolApprovalResolved::class => 'resolved',
        ];
    }

    public function requested(ToolApprovalRequested $event): void
    {
        $this->safely(function () use ($event) {
            $thread = $this->thread();
            $user = $this->actingUser();

            foreach ($event->pendingApprovals as $pending) {
                /** @var PendingApproval $pending */
                $tool = $this->findTool($event->agent, $pending->tool);

                if (! $tool || ! static::isWriteTool($tool)) {
                    continue;
                }

                ChangeRecord::query()->firstOrCreate([
                    'tool_call_id' => $pending->id,
                    'thread_id' => $thread?->id(),
                ], [
                    'tool' => $pending->tool,
                    'channel' => $thread?->connection(),
                    'outcome' => ChangeRecord::PENDING,
                    'requested_by' => $user?->id(),
                    'requested_by_name' => $user ? $this->name($user) : null,
                    'summary' => $pending->reason,
                    'arguments' => $pending->arguments,
                    'entries' => $this->planned($tool, $pending),
                ]);
            }
        });
    }

    public function invoking(InvokingTool $event): void
    {
        if (! ChangeLog::enabled() || ! static::isWriteTool($event->tool)) {
            return;
        }

        $this->running[$event->toolInvocationId] = [
            'tool' => ToolNameResolver::resolve($event->tool),
            'arguments' => $event->arguments,
            'entries' => [],
            'seen' => [],
        ];
    }

    /**
     * Remember an entry as the running write tool first found it, so its
     * "before" values survive until it's saved. (Statamic's own original
     * values can't be trusted by then: Entry::save() looks the entry up
     * again, and a stache that hands back the same object re-syncs them.)
     * ActsAsStatamicUser::matchingEntries() calls this for every match.
     */
    public function seen(EntryContract $entry, bool $replace = false): void
    {
        $key = array_key_last($this->running);

        if ($key === null || ! $entry->id() || (! $replace && isset($this->running[$key]['seen'][(string) $entry->id()]))) {
            return;
        }

        if (method_exists($entry, 'getCurrentDirtyStateAttributes')) {
            $this->running[$key]['seen'][(string) $entry->id()] = $entry->getCurrentDirtyStateAttributes();
        }
    }

    /**
     * Statamic fires this before writing an entry, while its original
     * values are still there to compare with.
     */
    public function saving(EntrySaving $event): void
    {
        $this->capture($event->entry, 'saved');
    }

    /**
     * Note a change to an entry made by the write tool that's running, if
     * any. Saves are noted automatically; WritesAsStatamicUser::saveAs()
     * calls this for working copies, which aren't entry saves.
     *
     * @param  'saved'|'working_copy'  $savedAs
     */
    public function capture(mixed $entry, string $savedAs): void
    {
        if ($this->running === [] || ! $entry instanceof EntryContract) {
            return;
        }

        $this->safely(function () use ($entry, $savedAs) {
            $key = array_key_last($this->running);
            $id = (string) ($entry->id() ?: spl_object_id($entry));
            [$before, $after] = $this->difference($entry, $this->running[$key]['seen'][$id] ?? null);

            $existing = $this->running[$key]['entries'][$id] ?? null;

            // Saved twice in one call: first values from the first save,
            // latest values from the last.
            if ($existing) {
                $before = $existing['before'] + $before;
                $after = array_merge($existing['after'], $after);
            }

            $this->running[$key]['entries'][$id] = [
                ...$this->describe($entry),
                'before' => $before,
                'after' => $after,
                'saved_as' => $savedAs,
            ];
        });
    }

    /**
     * Note a change the recorder can't see on its own (taxonomy terms, for
     * example) for the write tool that's running, if any.
     *
     * @param  array{id?: ?string, title?: ?string, collection?: ?string, site?: ?string}  $subject
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function note(array $subject, array $before, array $after, string $savedAs = 'saved'): void
    {
        if ($this->running === []) {
            return;
        }

        $this->safely(function () use ($subject, $before, $after, $savedAs) {
            $key = array_key_last($this->running);
            $subject = $this->subject($subject);

            $this->running[$key]['entries'][(string) ($subject['id'] ?? spl_object_id((object) $subject))] = [
                ...$subject,
                'before' => array_map(fn ($value) => $this->value($value), $before),
                'after' => array_map(fn ($value) => $this->value($value), $after),
                'saved_as' => $savedAs,
            ];
        });
    }

    public function invoked(ToolInvoked $event): void
    {
        $this->finish($event->toolInvocationId, $this->errorIn($event->result));
    }

    public function failed(ToolFailed $event): void
    {
        // The log is read by other people, so it keeps a plain message; the
        // details (which can include paths or data) go to the site's log.
        report($event->exception);

        $this->finish($event->toolInvocationId, 'The change failed because of an error on the site. The details are in the site\'s log.');
    }

    public function resolved(ToolApprovalResolved $event): void
    {
        $this->safely(function () use ($event) {
            $thread = $this->thread();
            $user = $this->actingUser();

            foreach ($event->toolResults as $result) {
                /** @var ToolResult $result */
                $record = ChangeRecord::query()
                    ->where('tool_call_id', $result->id)
                    ->where('thread_id', $thread?->id())
                    ->where('outcome', ChangeRecord::PENDING)
                    ->first();

                if (! $result->denied) {
                    // Normally already approved by invoked(); this only
                    // catches a call whose run was matched to a twin.
                    $record?->update([
                        'outcome' => ChangeRecord::APPROVED,
                        ...$this->decider($user),
                    ]);

                    continue;
                }

                if ($record) {
                    $record->update(['outcome' => ChangeRecord::REJECTED, ...$this->decider($user)]);

                    continue;
                }

                $tool = $this->findTool($event->agent, $result->name);

                if ($tool && static::isWriteTool($tool)) {
                    ChangeRecord::query()->create([
                        'tool_call_id' => $result->id,
                        'thread_id' => $thread?->id(),
                        'tool' => $result->name,
                        'channel' => $thread?->connection(),
                        'outcome' => ChangeRecord::REJECTED,
                        'requested_by' => $user?->id(),
                        'requested_by_name' => $user ? $this->name($user) : null,
                        'arguments' => $result->arguments,
                        'entries' => $this->planned($tool, new PendingApproval($result->id, $result->name, $result->arguments)),
                        ...$this->decider($user),
                    ]);
                }
            }
        });
    }

    /**
     * Tools that change content: anything on the add-on's safety layer.
     */
    public static function isWriteTool(object $tool): bool
    {
        return $tool instanceof Approvable
            && in_array(WritesAsStatamicUser::class, class_uses_recursive($tool), true);
    }

    /**
     * A write tool call that ran after its approval: fill in its pending
     * record, or start one if the request wasn't seen (say, the site only
     * just switched to Pro) and something changed.
     */
    protected function finish(string $invocationId, ?string $error): void
    {
        $run = $this->running[$invocationId] ?? null;
        unset($this->running[$invocationId]);

        if (! $run || ! ChangeLog::enabled()) {
            return;
        }

        $this->safely(function () use ($run, $error) {
            $thread = $this->thread();
            $user = $this->actingUser();

            $record = ChangeRecord::query()
                ->where('thread_id', $thread?->id())
                ->where('tool', $run['tool'])
                ->where('outcome', ChangeRecord::PENDING)
                ->oldest('id')
                ->get()
                ->first(fn (ChangeRecord $record): bool => $record->arguments == $run['arguments']);

            $values = [
                'outcome' => ChangeRecord::APPROVED,
                'entries' => array_values($run['entries']),
                'error' => $error,
                ...$this->decider($user),
            ];

            if ($record) {
                $record->update($values);

                return;
            }

            // No card and nothing changed: a request refused before any card
            // was shown (the model was told why). That isn't a change.
            if ($run['entries'] === []) {
                return;
            }

            ChangeRecord::query()->create([
                'thread_id' => $thread?->id(),
                'tool' => $run['tool'],
                'channel' => $thread?->connection(),
                'requested_by' => $user?->id(),
                'requested_by_name' => $user ? $this->name($user) : null,
                'arguments' => $run['arguments'],
                ...$values,
            ]);
        });
    }

    /**
     * The entries a tool says it will change, with their current values.
     *
     * @return list<array<string, mixed>>
     */
    protected function planned(Tool $tool, PendingApproval $pending): array
    {
        if (! method_exists($tool, 'plannedChanges')) {
            return [];
        }

        $planned = rescue(fn () => $tool->plannedChanges(new Request($pending->arguments, $pending->id)), [], report: true);

        return collect($planned)
            ->filter(fn ($change): bool => is_array($change) && (($change['entry'] ?? null) instanceof EntryContract || is_array($change['subject'] ?? null)))
            ->map(function (array $change): array {
                // Something that isn't an existing entry (a new entry, a term):
                // the tool describes it and gives both sides itself.
                if (! ($change['entry'] ?? null) instanceof EntryContract) {
                    return [
                        ...$this->subject($change['subject']),
                        'before' => array_map(fn ($value) => $this->value($value), (array) ($change['before'] ?? [])),
                        'after' => array_map(fn ($value) => $this->value($value), (array) ($change['after'] ?? [])),
                        'saved_as' => null,
                    ];
                }

                $entry = $change['entry'];
                $after = (array) ($change['after'] ?? []);
                $before = collect($after)->mapWithKeys(fn ($value, $key) => [$key => $this->value($this->current($entry, (string) $key))])->all();

                return [
                    ...$this->describe($entry),
                    'before' => $before,
                    'after' => array_map(fn ($value) => $this->value($value), $after),
                    'saved_as' => null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * What differs between the entry as the tool found it (or, failing
     * that, as Statamic loaded it) and as it is now.
     *
     * @param  array<string, mixed>|null  $seen
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    protected function difference(EntryContract $entry, ?array $seen): array
    {
        $original = $seen ?? (method_exists($entry, 'getOriginal') ? (array) $entry->getOriginal() : []);
        $current = method_exists($entry, 'getCurrentDirtyStateAttributes') ? $entry->getCurrentDirtyStateAttributes() : $entry->data()->all();

        $keys = collect(array_keys($original + $current))
            ->reject(fn ($key) => in_array($key, self::IGNORED, true))
            ->filter(fn ($key) => json_encode($original[$key] ?? null) !== json_encode($current[$key] ?? null));

        return [
            $keys->filter(fn ($key) => array_key_exists($key, $original))->mapWithKeys(fn ($key) => [$key => $this->value($original[$key])])->all(),
            $keys->filter(fn ($key) => array_key_exists($key, $current))->mapWithKeys(fn ($key) => [$key => $this->value($current[$key])])->all(),
        ];
    }

    protected function current(EntryContract $entry, string $key): mixed
    {
        $attributes = method_exists($entry, 'getCurrentDirtyStateAttributes') ? $entry->getCurrentDirtyStateAttributes() : [];

        return array_key_exists($key, $attributes) ? $attributes[$key] : $entry->get($key);
    }

    /**
     * @return array{id: ?string, title: string, collection: ?string, site: ?string}
     */
    protected function describe(EntryContract $entry): array
    {
        return [
            'id' => $entry->id() ? (string) $entry->id() : null,
            'title' => (string) ($entry->get('title') ?? $entry->slug() ?? ''),
            'collection' => $entry->collectionHandle(),
            'site' => $entry->locale(),
        ];
    }

    /**
     * @param  array<string, mixed>  $subject
     * @return array{id: ?string, title: string, collection: ?string, site: ?string}
     */
    protected function subject(array $subject): array
    {
        return [
            'id' => isset($subject['id']) ? (string) $subject['id'] : null,
            'title' => (string) ($subject['title'] ?? ''),
            'collection' => $subject['collection'] ?? null,
            'site' => $subject['site'] ?? null,
        ];
    }

    protected function value(mixed $value): mixed
    {
        // Bard's ProseMirror nodes are kept as readable text.
        if (BardContent::looksLikeBard($value)) {
            $value = BardContent::readable($value);
        }

        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $json !== false && mb_strlen($json) > self::MAX_VALUE_LENGTH
            ? '(too long to keep here: '.mb_strlen($json).' characters)'
            : $value;
    }

    protected function errorIn(mixed $result): ?string
    {
        $decoded = is_string($result) ? json_decode($result, true) : null;

        return is_array($decoded) && is_string($decoded['error'] ?? null) ? $decoded['error'] : null;
    }

    /**
     * @return array{decided_by: ?string, decided_by_name: ?string, decided_at: Carbon}
     */
    protected function decider(?StatamicUser $user): array
    {
        return [
            'decided_by' => $user?->id(),
            'decided_by_name' => $user ? $this->name($user) : null,
            'decided_at' => now(),
        ];
    }

    protected function findTool(Agent $agent, string $name): ?Tool
    {
        if (! $agent instanceof HasTools) {
            return null;
        }

        return $this->search(rescue(fn () => $agent->tools(), [], report: false), $name);
    }

    /**
     * @param  iterable<mixed>  $tools
     */
    protected function search(iterable $tools, string $name): ?Tool
    {
        foreach ($tools as $tool) {
            if ($tool instanceof Tool && ToolNameResolver::resolve($tool) === $name) {
                return $tool;
            }

            if (is_object($tool) && isset($tool->tools) && is_iterable($tool->tools) && ($nested = $this->search($tool->tools, $name))) {
                return $nested;
            }
        }

        return null;
    }

    protected function thread(): ?Thread
    {
        return $this->container->make(ThreadContext::class)->thread();
    }

    protected function actingUser(): ?StatamicUser
    {
        return $this->thread() ? $this->container->make(ActingUser::class)->find() : null;
    }

    protected function name(StatamicUser $user): string
    {
        // Never the email: the change log is shown to other people.
        return (string) ($user->name() ?: 'user '.$user->id());
    }

    protected function safely(Closure $callback): void
    {
        if (! ChangeLog::enabled()) {
            return;
        }

        try {
            $callback();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
