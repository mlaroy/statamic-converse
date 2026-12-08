<?php

namespace Cascadia\StatamicConverse\Accounts;

use Illuminate\Database\Eloquent\Model;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\User;

/**
 * Stands in for a Statamic user in Converse's linked accounts, which can only
 * point at an Eloquent model. Sites with flat-file users (Statamic's default)
 * have no model to link to, so each linked Statamic user gets one of these:
 * a row holding just their id. Sites with Eloquent users link the real model.
 *
 * @property string $id
 */
class StatamicAccount extends Model
{
    protected $table = 'statamic_converse_accounts';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['id'];

    public static function for(StatamicUser $user): static
    {
        return static::query()->firstOrCreate(['id' => (string) $user->id()]);
    }

    public function toStatamicUser(): ?StatamicUser
    {
        return User::find($this->id);
    }
}
