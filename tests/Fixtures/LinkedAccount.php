<?php

namespace Cascadia\StatamicConverse\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\User;

/**
 * An application user model a chat account can be linked to. Its
 * statamic_id points at the (in-memory) Statamic user.
 */
class LinkedAccount extends Model
{
    protected $table = 'test_accounts';

    protected $guarded = [];

    public function toStatamicUser(): ?StatamicUser
    {
        return User::find($this->statamic_id);
    }
}
