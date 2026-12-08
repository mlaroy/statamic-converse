<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Tools\Concerns\WritesAsStatamicUser;
use Laravel\Ai\Approvals\Approval;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

/**
 * Base class for tools that change content. See WritesAsStatamicUser.
 *
 * In handle(): resolve the user with actingUser() (catch CannotActException),
 * check each entry with refusal(), then save with saveAs().
 */
abstract class WriteTool implements Approvable, Tool
{
    use WritesAsStatamicUser;

    final public function shouldRequestApproval(Request $request): ?Approval
    {
        return Approval::required($this->approvalReason($request));
    }
}
