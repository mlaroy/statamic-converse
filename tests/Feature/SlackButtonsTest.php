<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Support\SlackDriver;
use Cascadia\StatamicConverse\Tests\Fixtures\LinkedAccount;
use Cascadia\StatamicConverse\Tests\Fixtures\RenameEntry;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Accounts\AccountLinker;
use Laravel\Converse\BotEvents\Action;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User as ConverseUser;
use Statamic\Facades\Entry;

/**
 * Approve and Reject buttons clicked in a Slack direct message.
 */
class SlackButtonsTest extends TestCase
{
    private function toolNames(): array
    {
        app(ToolRegistry::class)->register(RenameEntry::class);

        return array_map(fn ($tool) => $tool::class, app(ToolRegistry::class)->tools());
    }

    private function linkSlack(string $chatId, string $statamicId): void
    {
        Schema::create('test_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('statamic_id');
            $table->timestamps();
        });

        app(AccountLinker::class)->link('slack', new ConverseUser($chatId), LinkedAccount::create(['statamic_id' => $statamicId]));
    }

    /**
     * A block_actions payload the way Slack sends it for a button clicked
     * in a message (Slack's interactivity payload shape).
     *
     * @return array<string, mixed>
     */
    private function blockActions(string $channel, string $channelName, string $user = 'U0123'): array
    {
        return [
            'type' => 'block_actions',
            'user' => ['id' => $user, 'username' => 'mike', 'name' => 'mike', 'team_id' => 'T1'],
            'api_app_id' => 'A1',
            'container' => ['type' => 'message', 'message_ts' => '1796878402.327309', 'channel_id' => $channel, 'is_ephemeral' => false, 'thread_ts' => '1796870985.728139'],
            'channel' => ['id' => $channel, 'name' => $channelName],
            'message' => ['type' => 'message', 'ts' => '1796878402.327309', 'thread_ts' => '1796870985.728139', 'text' => 'Approval required'],
            'actions' => [['action_id' => 'converse_approve', 'block_id' => 'b1', 'value' => 'token-123', 'type' => 'button', 'action_ts' => '1796878410.111111']],
        ];
    }

    /**
     * The thread Converse resumes on for that click: the event's thread with
     * the clicking user and the event's direct message flag.
     *
     * @return array{0: Action, 1: Thread}
     */
    private function clicked(array $payload): array
    {
        config(['converse.connections.slack' => ['driver' => 'slack', 'token' => 'xoxb-test', 'signing_secret' => 'secret']]);
        Converse::agent('assistant', TestAgent::class)->connections(['slack']);
        $driver = app(ConverseManager::class)->instance('slack');
        $action = iterator_to_array((fn () => $this->actionEvents($payload))->call($driver), false)[0];
        $thread = $action->thread()->withBot('assistant')->withUser($action->user())->withDirectMessage($action->isDirectMessage());

        return [$action, $thread];
    }

    public function test_the_add_on_uses_its_slack_driver_for_slack_connections(): void
    {
        config(['converse.connections.slack-test' => ['driver' => 'slack', 'token' => 'xoxb-test', 'signing_secret' => 'secret']]);

        $this->assertInstanceOf(SlackDriver::class, app(ConverseManager::class)->instance('slack-test'));
    }

    public function test_a_slack_button_from_a_dm_resumes_with_the_same_tools_and_runs_as_the_person(): void
    {
        $this->entry('pages', 'about');
        $this->staff('editor-2', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'publish pages entries']);
        $this->linkSlack('U0123', 'editor-2');
        $request = new Request(['entries' => ['about']], 'call-slack-1');

        // The person's own message in their DM shows the card.
        $message = new Thread('slack', 'D0CQHES3VHT', '1796870985.728139', new ConverseUser('U0123', 'mike'), directMessage: true, bot: 'assistant');
        $original = app(ThreadContext::class)->for($message, fn () => $this->toolNames());

        // Their Approve click from that DM.
        [$action, $thread] = $this->clicked($this->blockActions('D0CQHES3VHT', 'directmessage'));
        [$tools, $approval, $result] = app(ThreadContext::class)->for($thread, fn () => [
            $this->toolNames(),
            (new UnpublishEntries)->shouldRequestApproval($request),
            json_decode((new UnpublishEntries)->handle($request), true),
        ]);

        $this->assertTrue($action->isDirectMessage());
        $this->assertSame($original, $tools);
        $this->assertContains(UnpublishEntries::class, $tools);
        $this->assertNotNull($approval);
        $this->assertFalse(Entry::find('pages-about')->published(), json_encode($result));
    }

    public function test_a_slack_button_in_a_channel_stays_a_channel(): void
    {
        $this->staff('editor-2', ['access cp', 'use converse assistant', 'view pages entries', 'publish pages entries']);
        $this->linkSlack('U0123', 'editor-2');

        [$action, $thread] = $this->clicked($this->blockActions('C0123GENERAL', 'general'));

        $this->assertFalse($action->isDirectMessage());
        $this->assertNotContains(UnpublishEntries::class, app(ThreadContext::class)->for($thread, fn () => $this->toolNames()));
    }

    public function test_a_click_acts_for_whoever_clicked_never_the_asker(): void
    {
        $this->staff('editor-2', ['access cp', 'use converse assistant']);
        $this->linkSlack('U0123', 'editor-2');

        [, $thread] = $this->clicked($this->blockActions('D0CQHES3VHT', 'directmessage', user: 'U-NOT-LINKED'));

        $this->expectException(CannotActException::class);
        app(ThreadContext::class)->for($thread, fn () => app(ActingUser::class)->resolve());
    }
}
