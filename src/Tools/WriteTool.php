<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\ApprovalAskers;
use Cascadia\StatamicConverse\Support\ApprovalText;
use Cascadia\StatamicConverse\Tools\Concerns\WritesAsStatamicUser;
use Illuminate\Container\Container;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Attachment;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use ReflectionMethod;
use Statamic\Contracts\Assets\Asset as AssetContract;
use Statamic\Contracts\Assets\AssetContainer;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Collection;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Contracts\Globals\Variables;
use Statamic\Contracts\Taxonomies\Taxonomy;
use Statamic\Contracts\Taxonomies\Term as TermContract;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Stringable;

/**
 * Base class for tools that change content. See WritesAsStatamicUser.
 *
 * In handle(): resolve the user with actingUser() (catch CannotActException),
 * check each entry with refusal(), then save with saveAs().
 *
 * Not offered on turns nobody asked for (schedules, prompts) or in shared
 * channels: Converse and the ToolRegistry both check shouldRegister().
 *
 * A tool that implements plan() (the add-on's own do) also gets:
 * - no card for a change that would be refused anyway: the refusal goes
 *   straight back to the model, and that tool call can never write;
 * - the card's plan remembered by tool call, so if what would happen has
 *   changed by the time it runs, it refuses instead (handle() calls
 *   approvedPlanProblem() with the plan worked out again).
 */
abstract class WriteTool implements Approvable, Tool
{
    use WritesAsStatamicUser;

    final public function shouldRequestApproval(Request $request): ?Approval
    {
        // Remember who asked; on a chat app button's resume, find them again.
        if ($thread = Container::getInstance()->make(ThreadContext::class)->thread()) {
            ApprovalAskers::remember($thread, $request->toolCallId());
            ApprovalAskers::resume($thread, $request->toolCallId());
        }

        $plan = $this->planForApproval($request);

        $this->rememberPlan($request, $plan);
        $this->forgetPlan($plan);

        // Fully refused when it was asked for: nothing would change, so
        // there's nothing to approve and the model hears why. Decided by the
        // stored plan, so a card stays a card when it's answered later.
        $stored = $plan === null ? null : $this->storedPlan($request);

        if ($stored !== null ? $stored['refused'] : is_string($plan)) {
            return null;
        }

        return Approval::required(ApprovalText::fit($this->approvalReason($request)));
    }

    public function shouldRegister(Thread $thread): bool
    {
        return Container::getInstance()->make(ActingUser::class)->refusal($thread) === null;
    }

    /**
     * What the change would do, or why it would be refused (a string).
     * Null when the tool doesn't say (then there are no plan checks).
     */
    protected function plan(StatamicUser $user, Request $request): mixed
    {
        return null;
    }

    protected function planForApproval(Request $request): mixed
    {
        if ((new ReflectionMethod($this, 'plan'))->getDeclaringClass()->getName() === self::class) {
            return null;
        }

        if (method_exists($this, 'proRefusal') && ($pro = $this->proRefusal())) {
            return $pro;
        }

        $user = Container::getInstance()->make(ActingUser::class)->find();

        return $user ? $this->plan($user, $request) : 'No one is signed in as a Statamic user for this chat, so this change can\'t run.';
    }

    /**
     * Why the change mustn't run now, or null. Call at the start of
     * handle() with the plan worked out again.
     */
    protected function approvedPlanProblem(Request $request, mixed $plan): ?string
    {
        if ($plan === null || ! $request->toolCallId()) {
            return null;
        }

        $stored = $this->storedPlan($request);

        if ($stored === null) {
            return 'There\'s no record of this change being shown for approval, so nothing was changed. Ask again.';
        }

        if ($stored['refused']) {
            return is_string($plan) ? $plan : 'This would have been refused when it was asked for, so nothing was changed. Ask again.';
        }

        if (is_string($plan)) {
            return null; // Refused now: handle() reports it.
        }

        if (! hash_equals($stored['fingerprint'], $this->fingerprint($plan))) {
            return 'This changed since you approved it, so nothing was changed. Ask again to see what it would do now.';
        }

        return null;
    }

    protected function rememberPlan(Request $request, mixed $plan): void
    {
        if ($plan === null || ! $request->toolCallId()) {
            return;
        }

        // Only the first time: the card the person saw is the one that counts.
        Cache::add($this->planKey($request), [
            'refused' => is_string($plan),
            'fingerprint' => is_string($plan) ? '' : $this->fingerprint($plan),
        ], now()->addSeconds(max(60, (int) config('converse.turns.approval_ttl', 3600)) + 600));
    }

    /**
     * @return array{refused: bool, fingerprint: string}|null
     */
    protected function storedPlan(Request $request): ?array
    {
        if (! $request->toolCallId()) {
            return null;
        }

        $stored = Cache::get($this->planKey($request));

        return is_array($stored) ? $stored : null;
    }

    /**
     * Tidy up anything a plan made (a temporary file, say).
     */
    protected function forgetPlan(mixed $plan): void {}

    protected function planKey(Request $request): string
    {
        // By channel, not thread id: a chat app button resumes on a thread
        // built from the button, whose id can differ. Tool call ids are unique.
        $thread = Container::getInstance()->make(ThreadContext::class)->thread();
        $where = $thread ? $thread->connection().':'.$thread->channel()->id() : '';

        return 'statamic-converse:plan:'.sha1(static::class.'|'.$where.'|'.$request->toolCallId());
    }

    /**
     * A plan as a fingerprint: what it changes (each field's before and
     * after values, CSV rows and their status, the upload's destination and
     * file) and which entries, assets, terms and globals by id. Other
     * fields on the same entry may change meanwhile (another approved card
     * in the same batch, say) without stopping it.
     */
    protected function fingerprint(mixed $plan): string
    {
        return sha1((string) json_encode($this->normalise($this->fingerprintPlan($plan))));
    }

    /**
     * The parts of a plan that say what it does. Tools can leave out values
     * worked out from things a sibling change may touch.
     */
    protected function fingerprintPlan(mixed $plan): mixed
    {
        return $plan;
    }

    protected function normalise(mixed $value): mixed
    {
        return match (true) {
            is_array($value) => array_map(fn ($item) => $this->normalise($item), $value),
            $value instanceof EntryContract => ['entry', $value->id()],
            $value instanceof AssetContract => ['asset', $value->id(), $value->size()],
            $value instanceof TermContract => ['term', $value->id()],
            $value instanceof Variables => ['globals', $value->id()],
            $value instanceof UploadedFile => ['file', is_file($value->getPathname()) ? sha1_file($value->getPathname()) : null],
            $value instanceof Attachment => ['attachment', $value->reference()],
            $value instanceof Field => ['field', $value->handle()],
            $value instanceof Blueprint => ['blueprint', $value->handle()],
            $value instanceof Collection => ['collection', $value->handle()],
            $value instanceof AssetContainer => ['container', $value->handle()],
            $value instanceof Taxonomy => ['taxonomy', $value->handle()],
            $value instanceof Stringable => (string) $value,
            is_object($value) => get_class($value),
            default => $value,
        };
    }
}
