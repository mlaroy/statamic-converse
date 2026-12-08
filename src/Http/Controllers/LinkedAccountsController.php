<?php

namespace Cascadia\StatamicConverse\Http\Controllers;

use Cascadia\StatamicConverse\Accounts\LinkedAccounts;
use Cascadia\StatamicConverse\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Converse\Models\LinkedAccount;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\User;

/**
 * CP > Tools > Assistant > Linked accounts: the chat accounts that act as
 * the signed-in user. They only ever see and unlink their own.
 */
class LinkedAccountsController
{
    public function index(): Response
    {
        $user = $this->user();

        return Inertia::render('statamic-converse::LinkedAccounts', [
            'title' => __('Linked chat accounts'),
            'assistantUrl' => cp_route('converse.assistant'),
            'accounts' => LinkedAccounts::for($user)->latest()->get()->map(fn (LinkedAccount $account): array => [
                'id' => $account->id,
                'platform' => $this->platform($account->connection),
                'connection' => $account->connection,
                'name' => $account->user()->name(),
                'username' => $account->user()->username(),
                'externalId' => $account->external_id,
                'linkedAt' => $account->created_at?->toIso8601String(),
                'unlinkUrl' => cp_route('converse.accounts.destroy', $account->id),
            ])->values()->all(),
        ]);
    }

    public function destroy(string $account): RedirectResponse
    {
        LinkedAccounts::for($this->user())->whereKey($account)->firstOrFail()->delete();

        return redirect(cp_route('converse.accounts'));
    }

    protected function user(): StatamicUser
    {
        $user = User::current();

        abort_unless(Permissions::canUseAssistant($user), 403);

        return $user;
    }

    protected function platform(string $connection): string
    {
        return Str::headline((string) (config("converse.connections.{$connection}.driver") ?? $connection));
    }
}
