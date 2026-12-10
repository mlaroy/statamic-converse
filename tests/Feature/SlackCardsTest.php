<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Laravel\Converse\Approval;
use Laravel\Converse\ApprovalTool;
use Laravel\Converse\ConverseManager;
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
}
