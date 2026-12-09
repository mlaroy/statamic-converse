<?php

namespace Cascadia\StatamicConverse\Tools\Concerns;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Cascadia\StatamicConverse\Support\ApprovalText;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Entry as EntryContract;

/**
 * The safety layer for tools that change content. Every change:
 *
 * - needs a person to approve it, with a reason that says what will change
 *   (withoutApproval() is ignored);
 * - runs as the Statamic user who asked, and only if they could make the
 *   same change in the control panel (Statamic's own entry policies);
 * - is saved with that user as updated_by;
 * - respects revisions: refused, or saved as a working copy (config);
 * - on Pro, lands in the change record with its before and after values
 *   (see ChangeRecorder; nothing to do in the tool besides using saveAs()).
 *
 * Prefer extending Cascadia\StatamicConverse\Tools\WriteTool, which also
 * stops a subclass from overriding the approval.
 */
trait WritesAsStatamicUser
{
    use ActsAsStatamicUser;
    use InteractsWithApprovals;

    /**
     * Always ask a person first, whatever the caller configured.
     */
    public function shouldRequestApproval(Request $request): ?Approval
    {
        return Approval::required(ApprovalText::fit($this->approvalReason($request)));
    }

    /**
     * What will change, shown on the approval card, e.g. "Publish "About" (draft → published)".
     */
    abstract protected function approvalReason(Request $request): string;

    /**
     * The entries this call would change and their new values, for the Pro
     * change record (a rejected call keeps this list, since nothing ran).
     * Optional: tools that don't say still get recorded, with the entries
     * they actually saved once approved.
     *
     * For something that isn't an existing entry (a new entry, a term),
     * describe it instead: ['subject' => [id, title, collection, site],
     * 'before' => [...], 'after' => [...]].
     *
     * @return list<array{entry?: EntryContract, subject?: array<string, mixed>, before?: array<string, mixed>, after: array<string, mixed>}>
     */
    public function plannedChanges(Request $request): array
    {
        return [];
    }

    /**
     * Why the user can't make this change, or null when they can.
     *
     * @param  array<int, string>  $abilities  Entry policy abilities, e.g. ['edit', 'publish'].
     */
    protected function refusal(StatamicUser $user, EntryContract $entry, array $abilities = ['edit'], bool $allowWorkingCopy = true): ?string
    {
        $title = (string) ($entry->get('title') ?? $entry->slug());

        foreach ($abilities as $ability) {
            if (! Gate::forUser($user)->allows($ability, $entry)) {
                return "{$this->userName($user)} doesn't have permission to {$ability} \"{$title}\" in the control panel.";
            }
        }

        if ($entry->revisionsEnabled() && (! $allowWorkingCopy || config('statamic-converse.revisions') !== 'working_copy')) {
            return "\"{$title}\" uses revisions, so make this change in the control panel where it goes through review.";
        }

        return null;
    }

    /**
     * The version of an entry a change should start from: its pending
     * working copy when the collection uses revisions and there is one (so
     * an editor's unpublished changes aren't overwritten), otherwise the
     * entry itself. The change log takes its "before" values from it.
     */
    protected function editable(EntryContract $entry): EntryContract
    {
        if (! $entry->revisionsEnabled() || ! $entry->hasWorkingCopy()) {
            return $entry;
        }

        $copy = $entry->fromWorkingCopy();
        Container::getInstance()->make(ChangeRecorder::class)->seen($copy, replace: true);

        return $copy;
    }

    /**
     * Save as the user: updated_by is set, and on collections with revisions
     * (when allowed) the change becomes a working copy instead of going live.
     *
     * @return 'saved'|'working_copy'
     */
    protected function saveAs(EntryContract $entry, StatamicUser $user, ?string $message = null): string
    {
        if ($entry->revisionsEnabled()) {
            Container::getInstance()->make(ChangeRecorder::class)->capture($entry, 'working_copy');

            $entry->makeWorkingCopy()->user($user)->message($message ?? 'Changed from the assistant')->save();

            return 'working_copy';
        }

        $entry->updateLastModified($user)->save();

        return 'saved';
    }
}
