<?php

namespace Cascadia\StatamicConverse\Accounts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Laravel\Converse\Models\LinkedAccount;
use Statamic\Contracts\Auth\User as StatamicUser;

/**
 * The chat accounts linked to one Statamic user: through their
 * StatamicAccount (flat-file users) or their own model (database users).
 * Accounts linked to some other model aren't found here.
 */
class LinkedAccounts
{
    /**
     * @return Builder<LinkedAccount>
     */
    public static function for(StatamicUser $user): Builder
    {
        $owners = [[(new StatamicAccount)->getMorphClass(), (string) $user->id()]];

        if (method_exists($user, 'model') && ($model = $user->model()) instanceof Model) {
            $owners[] = [$model->getMorphClass(), (string) $model->getKey()];
        }

        return LinkedAccount::query()->where(function (Builder $query) use ($owners): void {
            foreach ($owners as [$type, $id]) {
                $query->orWhere(fn (Builder $query) => $query->where('account_type', $type)->where('account_id', $id));
            }
        });
    }

    /**
     * Removes the user's links and their StatamicAccount, e.g. when the
     * user is deleted.
     */
    public static function forget(StatamicUser $user): void
    {
        static::for($user)->delete();

        StatamicAccount::query()->whereKey((string) $user->id())->delete();
    }
}
