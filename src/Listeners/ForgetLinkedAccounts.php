<?php

namespace Cascadia\StatamicConverse\Listeners;

use Cascadia\StatamicConverse\Accounts\LinkedAccounts;
use Cascadia\StatamicConverse\Accounts\StatamicAccount;
use Illuminate\Support\Facades\Schema;
use Laravel\Converse\Models\LinkedAccount;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Events\UserDeleted;

/**
 * A deleted user's chat accounts stop acting as anyone: their linked
 * accounts and StatamicAccount row go too. Found by Statamic's listener
 * discovery.
 */
class ForgetLinkedAccounts
{
    public function handle(UserDeleted $event): void
    {
        if (! $event->user instanceof StatamicUser || ! $this->hasTables()) {
            return;
        }

        LinkedAccounts::forget($event->user);
    }

    protected function hasTables(): bool
    {
        return Schema::connection((new LinkedAccount)->getConnectionName())->hasTable((new LinkedAccount)->getTable())
            && Schema::connection((new StatamicAccount)->getConnectionName())->hasTable((new StatamicAccount)->getTable());
    }
}
