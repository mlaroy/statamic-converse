<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\ApprovalText;
use Cascadia\StatamicConverse\Tools\Concerns\WritesAsStatamicUser;
use Illuminate\Container\Container;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Thread;

/**
 * Base class for tools that change content. See WritesAsStatamicUser.
 *
 * In handle(): resolve the user with actingUser() (catch CannotActException),
 * check each entry with refusal(), then save with saveAs().
 *
 * Not offered on turns nobody asked for (schedules, prompts) or in shared
 * channels: Converse and the ToolRegistry both check shouldRegister().
 */
abstract class WriteTool implements Approvable, Tool
{
    use WritesAsStatamicUser;

    final public function shouldRequestApproval(Request $request): ?Approval
    {
        return Approval::required(ApprovalText::fit($this->approvalReason($request)));
    }

    public function shouldRegister(Thread $thread): bool
    {
        return Container::getInstance()->make(ActingUser::class)->refusal($thread) === null;
    }
}
