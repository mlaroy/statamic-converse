<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Accounts\StatamicAccount;
use Cascadia\StatamicConverse\Tests\TestCase;
use Inertia\Testing\AssertableInertia;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\Models\LinkedAccount;
use Laravel\Converse\User as ConverseUser;
use Statamic\Events\UserDeleted;

/**
 * CP > Tools > Assistant > Linked accounts: people see and unlink only
 * their own chat accounts.
 */
class LinkedAccountsPageTest extends TestCase
{
    private function link(string $statamicId, string $chatId, string $connection = 'slack'): LinkedAccount
    {
        return app(AccountLinker::class)->link(
            $connection,
            new ConverseUser($chatId, "Name {$chatId}", "user.{$chatId}"),
            StatamicAccount::query()->firstOrCreate(['id' => $statamicId]),
        );
    }

    public function test_a_user_sees_only_their_own_linked_accounts(): void
    {
        $me = $this->staff('me', ['access cp', 'use converse assistant']);
        $this->staff('someone-else', ['access cp', 'use converse assistant']);
        $this->link('me', 'U-MINE');
        $this->link('me', '555', 'telegram');
        $this->link('someone-else', 'U-THEIRS');

        $this->actingAs($me)
            ->get(cp_route('converse.accounts'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('statamic-converse::LinkedAccounts', false)
                ->has('accounts', 2)
                ->where('accounts', fn ($accounts) => collect($accounts)->pluck('externalId')->sort()->values()->all() === ['555', 'U-MINE'])
                ->where('accounts', fn ($accounts) => collect($accounts)->firstWhere('externalId', 'U-MINE')['username'] === 'user.U-MINE'
                    && collect($accounts)->firstWhere('externalId', 'U-MINE')['platform'] === 'Slack'));
    }

    public function test_a_user_can_unlink_their_own_account(): void
    {
        $me = $this->staff('me', ['access cp', 'use converse assistant']);
        $linked = $this->link('me', 'U-MINE');

        $this->actingAs($me)
            ->delete(cp_route('converse.accounts.destroy', $linked->id))
            ->assertRedirect(cp_route('converse.accounts'));

        $this->assertNull(LinkedAccount::find($linked->id));
    }

    public function test_a_user_cant_unlink_someone_elses_account(): void
    {
        $me = $this->staff('me', ['access cp', 'use converse assistant']);
        $this->staff('someone-else', ['access cp', 'use converse assistant']);
        $theirs = $this->link('someone-else', 'U-THEIRS');

        $this->actingAs($me)
            ->delete(cp_route('converse.accounts.destroy', $theirs->id))
            ->assertNotFound();

        $this->assertNotNull(LinkedAccount::find($theirs->id));
    }

    public function test_it_needs_the_assistant_permission(): void
    {
        $user = $this->staff('cp-only', ['access cp']);
        $linked = $this->link('cp-only', 'U-1');

        $this->actingAs($user)->get(cp_route('converse.accounts'))->assertForbidden();
        $this->actingAs($user)->delete(cp_route('converse.accounts.destroy', $linked->id))->assertForbidden();
    }

    public function test_deleting_a_user_removes_their_links_and_account_row(): void
    {
        $gone = $this->staff('gone', ['access cp']);
        $this->staff('stays', ['access cp']);
        $this->link('gone', 'U-GONE');
        $this->link('gone', '777', 'telegram');
        $kept = $this->link('stays', 'U-STAYS');

        event(new UserDeleted($gone));

        $this->assertSame([$kept->id], LinkedAccount::query()->pluck('id')->all());
        $this->assertFalse(StatamicAccount::query()->whereKey('gone')->exists());
        $this->assertTrue(StatamicAccount::query()->whereKey('stays')->exists());
    }
}
