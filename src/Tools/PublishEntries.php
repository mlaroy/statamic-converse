<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Approvals\ApprovalList;
use Cascadia\StatamicConverse\Approvals\SummaryCards;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Entry;
use Stringable;

/**
 * Publishes entries (one or many). A batch is one approval that names every
 * entry; on Pro a big batch gets a summary card (ApprovalList). All or nothing: if any entry can't be found or the user can't
 * publish it, nothing changes. Collections with revisions are refused.
 */
class PublishEntries extends WriteTool
{
    /** The free edition's limit; Pro allows more. See SummaryCards::maxBatch(). */
    public const MAX_BATCH = SummaryCards::FREE_MAX_BATCH;

    protected bool $publish = true;

    public function name(): string
    {
        return $this->publish ? 'publish_entries' : 'unpublish_entries';
    }

    public function description(): Stringable|string
    {
        return $this->publish
            ? 'Publish one or more entries so they appear on the website. Pass every entry in one call; a person approves the whole batch.'
            : 'Unpublish one or more entries so they no longer appear on the website. Nothing is deleted. Pass every entry in one call; a person approves the whole batch.';
    }

    protected function approvalReason(Request $request): string
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $from = $this->publish ? 'draft' : 'published';
        $to = $this->publish ? 'published' : 'draft';

        $references = collect($this->references($request));
        $verb = $this->publish ? 'Publish' : 'Unpublish';
        $heading = "{$verb} {$references->count()} ".str('entry')->plural($references->count()).' on the live website:';

        if (! $user) {
            return $heading."\n".$references->map(fn (string $reference): string => "• {$reference}")->implode("\n")
                ."\n\nNo one is signed in as a Statamic user for this chat, so this change can't run.";
        }

        $list = ApprovalList::make($verb, 'on the live website')->heading($heading);

        foreach ($references as $reference) {
            $entry = $this->findEntry($user, $reference);

            match (true) {
                ! $entry => $list->add($this->matchingEntries($user, $reference)->count() > 1
                    ? "• {$reference} (matches more than one entry; will be refused)"
                    : "• {$reference} (not found; will be refused)", 'refused'),
                $entry->published() === $this->publish => $list->add("• {$this->label($entry)} (already {$to})", 'unchanged', $entry->collection()?->title()),
                // The same checks the change runs, so the card never promises what will be refused.
                ($refusal = $this->refusal($user, $entry, ['edit', 'publish'], allowWorkingCopy: false)) !== null => $list->add("• {$this->label($entry)} (will be refused: ".rtrim($refusal, '.').')', 'refused', $entry->collection()?->title()),
                default => $list->add("• {$this->label($entry)} ({$from} → {$to})", 'change', $entry->collection()?->title()),
            };
        }

        return $list->render([
            'change' => ["goes from {$from} to {$to}", "go from {$from} to {$to}"],
            'unchanged' => ["is already {$to}", "are already {$to}"],
            'refused' => 'will be refused',
        ]);
    }

    /**
     * The entries to change, or why the batch can't run. All or nothing:
     * one entry that can't be found or changed refuses the whole batch.
     *
     * @return array{entries: array<string, Entry>}|string
     */
    protected function plan(StatamicUser $user, Request $request): array|string
    {
        $references = $this->references($request);

        if ($references === []) {
            return 'Name at least one entry.';
        }

        if (count($references) > SummaryCards::maxBatch()) {
            return 'At most '.SummaryCards::maxBatch().' entries at a time.';
        }

        $entries = [];

        foreach ($references as $reference) {
            $entry = $this->findEntry($user, $reference);

            if (! $entry) {
                return $this->missingEntry($user, $reference);
            }

            if ($refusal = $this->refusal($user, $entry, ['edit', 'publish'], allowWorkingCopy: false)) {
                return $refusal;
            }

            $entries[$entry->id()] = $entry;
        }

        if (collect($entries)->every(fn ($entry) => $entry->published() === $this->publish)) {
            return 'Every entry is already '.($this->publish ? 'published' : 'a draft').', so there\'s nothing to change.';
        }

        return ['entries' => $entries];
    }

    public function plannedChanges(Request $request): array
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();

        if (! $user) {
            return [];
        }

        return collect($this->references($request))
            ->map(fn (string $reference) => $this->findEntry($user, $reference))
            ->filter(fn ($entry): bool => $entry !== null && $entry->published() !== $this->publish)
            ->unique(fn ($entry) => $entry->id())
            ->map(fn ($entry): array => ['entry' => $entry, 'after' => ['published' => $this->publish]])
            ->values()
            ->all();
    }

    /**
     * Which entries, and whether each is published right now.
     */
    protected function fingerprintPlan(mixed $plan): mixed
    {
        return is_array($plan) ? array_map(fn ($entry) => [$entry->id(), $entry->published()], $plan['entries']) : $plan;
    }

    public function handle(Request $request): Stringable|string
    {
        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage().' Nothing was changed.');
        }

        $plan = $this->plan($user, $request);

        if ($problem = $this->approvedPlanProblem($request, $plan)) {
            return $this->error($problem);
        }

        if (is_string($plan)) {
            return $this->error($plan.' Nothing was changed.');
        }

        $entries = $plan['entries'];

        $changed = [];
        $unchanged = [];

        foreach ($entries as $entry) {
            if ($entry->published() === $this->publish) {
                $unchanged[] = (string) $entry->get('title');

                continue;
            }

            $entry->published($this->publish);
            $this->saveAs($entry, $user);
            $changed[] = $this->summarize($entry);
        }

        return json_encode([
            $this->publish ? 'published' : 'unpublished' => $changed,
            $this->publish ? 'already_published' : 'already_draft' => $unchanged,
            'by' => $this->userName($user),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<int, string>
     */
    protected function references(Request $request): array
    {
        return collect((array) ($request['entries'] ?? []))
            ->map(fn ($reference): string => trim((string) $reference))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'entries' => $schema->array()->items($schema->string())->required()
                ->description('Ids, slugs, URLs or exact titles of the entries, all in this one call.'),
        ];
    }
}
