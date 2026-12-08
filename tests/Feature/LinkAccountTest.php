<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Accounts\StatamicAccount;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Tests\TestCase;
use Illuminate\Support\Facades\Bus;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\Accounts\PendingLink;
use Laravel\Converse\BotEvents\Message;
use Laravel\Converse\Jobs\FinishAccountLink;
use Laravel\Converse\Thread;
use Laravel\Converse\User as ConverseUser;

/**
 * Connecting a Slack (or Telegram...) account to a flat-file Statamic user
 * through Converse's link page, then acting as that user from Slack.
 */
class LinkAccountTest extends TestCase
{
    private function pendingLink(string $slackId = 'U123'): PendingLink
    {
        $thread = new Thread('slack', 'D123', null, new ConverseUser($slackId, 'Sam', 'sam.real'), directMessage: true, bot: 'assistant');
        $message = Message::make($thread, 'publish the about page', new ConverseUser($slackId, 'Sam', 'sam.real'), now()->toDateTimeImmutable())->withDirectMessage();

        return app(AccountLinker::class)->request($message, $thread);
    }

    public function test_guests_are_sent_to_the_control_panel_login(): void
    {
        $link = $this->pendingLink();

        $this->get(app(AccountLinker::class)->linkUrl($link))->assertRedirect(cp_route('login'));
    }

    public function test_the_link_page_names_the_slack_account_and_the_statamic_user(): void
    {
        $user = $this->staff('editor-1', ['access cp'])->set('name', 'Edie Editor');
        $link = $this->pendingLink();

        $this->actingAs($user)
            ->get(app(AccountLinker::class)->linkUrl($link))
            ->assertOk()
            ->assertSee('Connect your Slack account')
            ->assertSee('Edie Editor')
            ->assertSee('editor-1@example.com')
            ->assertSeeInOrder(['Platform', 'Slack', 'Username', '@sam.real', 'Display name', 'Sam', 'Account id', 'U123'])
            ->assertSee('A direct message with the bot');
    }

    public function test_the_link_page_warns_about_links_sent_by_someone_else(): void
    {
        $user = $this->staff('editor-1', ['access cp']);

        $this->actingAs($user)
            ->get(app(AccountLinker::class)->linkUrl($this->pendingLink()))
            ->assertSee('Only continue if you opened this link from your own direct message with the bot.')
            ->assertSee('If someone sent it to you, close this page.');
    }

    public function test_a_flat_file_statamic_user_can_link_and_then_act_from_slack(): void
    {
        Bus::fake([FinishAccountLink::class]);

        $user = $this->staff('editor-1', ['access cp']);
        $link = $this->pendingLink('U123');

        $this->actingAs($user)
            ->post(route('converse.accounts.link.store', ['token' => $link->token()]))
            ->assertRedirect('/cp');

        $this->assertTrue(StatamicAccount::query()->whereKey('editor-1')->exists());

        $acting = $this->inThread('slack', 'U123', fn () => app(ActingUser::class)->resolve());
        $this->assertSame('editor-1', $acting->id());

        // Someone else's Slack account is still not linked.
        $this->expectExceptionMessage("isn't connected");
        $this->inThread('slack', 'U999', fn () => app(ActingUser::class)->resolve());
    }

    public function test_a_link_token_works_once(): void
    {
        Bus::fake([FinishAccountLink::class]);

        $user = $this->staff('editor-1', ['access cp']);
        $link = $this->pendingLink();
        $url = route('converse.accounts.link.store', ['token' => $link->token()]);

        $this->actingAs($user)->post($url)->assertRedirect();
        $this->actingAs($user)->post($url)->assertNotFound();
    }
}
