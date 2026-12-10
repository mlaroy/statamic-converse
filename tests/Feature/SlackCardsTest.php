<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\Drivers\TeamsDriver;
use Cascadia\StatamicConverse\Support\Drivers\TelegramDriver;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Inertia\Testing\AssertableInertia;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\Drivers\Telegram\RichMessageRenderer;
use Laravel\Converse\Facades\Converse;

/**
 * Slack approval cards: the reason says what changes; raw ids stay out.
 */
class SlackCardsTest extends TestCase
{
    private function card(string $tool, array $arguments, string $reason = 'Publish 2 entries on the live website:'): string
    {
        config(['converse.connections.slack' => ['driver' => 'slack', 'token' => 'xoxb-test', 'signing_secret' => 'secret']]);
        Converse::agent('assistant', TestAgent::class)->connections(['slack']);
        $driver = app(ConverseManager::class)->instance('slack');
        $card = (fn () => $this->approvalCard(new Approval('token', [new ApprovalTool('call-1', $tool, $arguments, $reason)])))->call($driver);

        return print_r($card, true);
    }

    public function test_the_add_ons_write_tools_show_only_their_reason_by_default(): void
    {
        $this->entry('pages', 'about');
        $text = $this->card('publish_entries', ['entries' => ['pages-about', 'pages-contact']]);

        $this->assertStringContainsString('Publish 2 entries on the live website:', $text);
        $this->assertStringNotContainsString('pages-about', $text);
        $this->assertStringContainsString('Approve', $text);
    }

    public function test_readable_shows_entries_by_title_and_slug(): void
    {
        config(['statamic-converse.card_arguments' => 'readable']);
        $this->entry('pages', 'about');

        $text = $this->card('publish_entries', ['entries' => ['pages-about', 'missing-id']]);

        $this->assertStringContainsString('About (about), missing-id', $text);
    }

    public function test_raw_keeps_converses_arguments_and_other_tools_always_show_theirs(): void
    {
        config(['statamic-converse.card_arguments' => 'raw']);
        $this->assertStringContainsString('pages-about', $this->card('publish_entries', ['entries' => ['pages-about']]));

        config(['statamic-converse.card_arguments' => 'none']);
        $this->assertStringContainsString('some-site-arg', $this->card('a_sites_own_tool', ['target' => 'some-site-arg'], 'Do a thing'));
    }

    public function test_teams_and_telegram_use_the_same_card_arguments(): void
    {
        config([
            'converse.connections.teams' => ['driver' => 'teams', 'app_id' => 'a', 'app_password' => 'b'],
            'converse.connections.telegram' => ['driver' => 'telegram', 'bot_token' => '123:abc'],
        ]);

        $this->assertInstanceOf(TeamsDriver::class, app(ConverseManager::class)->instance('teams'));
        $this->assertInstanceOf(TelegramDriver::class, app(ConverseManager::class)->instance('telegram'));
    }

    public function test_the_control_panel_details_follow_the_same_setting(): void
    {
        $this->entry('pages', 'about');
        $user = $this->staff('editor', ['access cp', 'use converse assistant']);
        $url = fn ($tool) => cp_route('converse.card-arguments', ['tool' => $tool, 'arguments' => json_encode(['entries' => ['pages-about']])]);

        $this->actingAs($user)->get(cp_route('converse.assistant'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('cardArguments.mode', 'none')
                ->where('cardArguments.tools', fn ($tools) => collect($tools)->contains('publish_entries')));

        $this->assertSame([], $this->actingAs($user)->getJson($url('publish_entries'))->json('arguments'));

        config(['statamic-converse.card_arguments' => 'readable']);
        $this->assertSame(['entries' => 'About (about)'], $this->actingAs($user)->getJson($url('publish_entries'))->json('arguments'));
        $this->assertSame(['entries' => ['pages-about']], $this->actingAs($user)->getJson($url('a_sites_own_tool'))->json('arguments'));

        $this->actingAs($this->staff('nobody', ['access cp']))->getJson($url('publish_entries'))->assertForbidden();
    }

    public function test_telegram_puts_a_multi_line_reason_below_the_table_one_line_each(): void
    {
        config(['converse.connections.telegram' => ['driver' => 'telegram', 'bot_token' => '123:abc']]);
        Converse::agent('assistant', TestAgent::class)->connections(['telegram']);
        $driver = app(ConverseManager::class)->instance('telegram');
        $render = fn (string $reason): string => RichMessageRenderer::render((fn () => $this->approvalCard(new Approval('token', [new ApprovalTool('call-1', 'unpublish_entries', ['entries' => ['a']], $reason)])))->call($driver))['rich_message']['html'];

        $html = $render("Unpublish 2 entries on the live website:\n• Orchard Farmhouse [listings]\n• Hillside Duplex [listings]");

        $this->assertStringContainsString('<th>Tool</th><td>unpublish_entries</td>', $html);
        $this->assertStringNotContainsString('<th>Reason</th>', $html);
        $this->assertStringContainsString('<p>Unpublish 2 entries on the live website:</p><p>• Orchard Farmhouse [listings]</p><p>• Hillside Duplex [listings]</p>', $html);

        $this->assertStringContainsString('<th>Reason</th><td>Publish one thing</td>', $render('Publish one thing'));
    }
}
