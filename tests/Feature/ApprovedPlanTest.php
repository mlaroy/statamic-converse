<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Concerns\CallsTools;
use Cascadia\StatamicConverse\Tests\Concerns\ChatsInTheControlPanel;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\ImportCsv;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\UpdateEntry;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Facades\Converse;
use Statamic\Facades\Entry;

/**
 * What runs is what was approved: the card's plan is remembered per tool
 * call and checked again when it runs.
 */
class ApprovedPlanTest extends TestCase
{
    use CallsTools;
    use ChatsInTheControlPanel;
    use HasListings;

    protected ?string $edition = 'pro';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpListings();
    }

    protected function tearDown(): void
    {
        $this->tearDownListings();

        parent::tearDown();
    }

    private function super()
    {
        return $this->staff('super', super: true);
    }

    private function publish(Request $request): array
    {
        return json_decode($this->as($this->super(), fn () => (new PublishEntries)->handle($request)), true);
    }

    public function test_an_unchanged_plan_runs(): void
    {
        $this->entry('pages', 'about', published: false);
        $request = new Request(['entries' => ['about']], 'call-same');

        $this->assertNotNull($this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request)));
        $this->publish($request);

        $this->assertTrue(Entry::find('pages-about')->published());
    }

    public function test_another_entry_turning_up_with_that_name_refuses_the_run(): void
    {
        $this->entry('pages', 'about', published: false);
        $request = new Request(['entries' => ['about']], 'call-drift');

        $this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request));
        $this->entry('articles', 'about', published: false);

        $this->assertArrayHasKey('error', $this->publish($request));
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_an_unrelated_edit_doesnt_stop_an_approved_publish(): void
    {
        $this->entry('pages', 'about', published: false);
        $request = new Request(['entries' => ['about']], 'call-unrelated');

        $this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request));
        Entry::find('pages-about')->set('title', 'About us')->save();
        $this->publish($request);

        $this->assertTrue(Entry::find('pages-about')->published());
    }

    public function test_a_refused_request_gets_no_card_and_never_writes_later(): void
    {
        $request = new Request(['entries' => ['about']], 'call-refused');

        $this->assertNull($this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request)));

        $this->entry('pages', 'about', published: false);

        $this->assertStringContainsString('would have been refused', $this->publish($request)['error']);
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_a_call_never_shown_for_approval_is_refused(): void
    {
        $this->entry('pages', 'about', published: false);

        $this->assertStringContainsString("There's no record of this change being shown for approval", $this->publish(new Request(['entries' => ['about']], 'call-never'))['error']);
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_a_card_stays_a_card_when_answered_after_things_changed(): void
    {
        $this->entry('pages', 'about', published: false);
        $request = new Request(['entries' => ['about']], 'call-stays');

        $this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request));
        Entry::find('pages-about')->delete();

        $this->assertNotNull($this->as($this->super(), fn () => (new PublishEntries)->shouldRequestApproval($request)));
        $this->assertArrayHasKey('error', $this->publish($request));
    }

    /**
     * The whole thing in the control panel chat: the card goes out, the
     * content changes, then the person approves.
     */
    private function publishInTheChat(\Closure $meanwhile): void
    {
        Converse::agent('test-bot', TestAgent::class)->connections(['cp']);
        config(['statamic-converse.bot' => 'test-bot']);
        TestAgent::fake([new ToolCall('call-1', 'publish_entries', ['entries' => ['about', 'contact']]), 'Done.']);
        $user = $this->super();

        $thread = $this->ask($user, 'Publish about and contact');
        $this->assertCount(1, $this->cards());
        $meanwhile();
        $this->answer($user, $thread, approve: true);
    }

    public function test_in_the_chat_a_change_after_the_card_stops_the_approved_run(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->entry('pages', 'contact', published: false);

        // Someone publishes one of them before the card is answered.
        $this->publishInTheChat(fn () => Entry::find('pages-contact')->published(true)->save());

        $this->assertStringContainsString('This changed since you approved it', $this->toolResult()['error']);
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_in_the_chat_an_unchanged_card_runs_when_approved(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->entry('pages', 'contact', published: false);

        $this->publishInTheChat(fn () => null);

        $this->assertArrayNotHasKey('error', $this->toolResult());
        $this->assertTrue(Entry::find('pages-about')->published());
        $this->assertTrue(Entry::find('pages-contact')->published());
    }

    // Pro tools

    public function test_a_change_made_after_the_card_is_refused_at_run_time(): void
    {
        $this->listing('harbour-view');
        $request = new Request(['entry' => 'harbour-view', 'fields' => [['handle' => 'price', 'value' => '525000']]], 'call-m2');
        $user = $this->lister();

        $this->assertNotNull($this->as($user, fn () => (new UpdateEntry)->shouldRequestApproval($request)));

        // Someone else edits the entry before the person approves.
        Entry::find('listings-harbour-view')->set('price', 450000)->save();

        $result = json_decode($this->as($user, fn () => (new UpdateEntry)->handle($request)), true);

        $this->assertStringContainsString('This changed since you approved it', $result['error']);
        $this->assertSame(450000, Entry::find('listings-harbour-view')->get('price'));
    }

    public function test_an_unchanged_field_change_runs(): void
    {
        $this->listing('harbour-view');
        $request = new Request(['entry' => 'harbour-view', 'fields' => [['handle' => 'price', 'value' => '525000']]], 'call-same');
        $user = $this->lister();

        $this->as($user, fn () => (new UpdateEntry)->shouldRequestApproval($request));
        $this->as($user, fn () => (new UpdateEntry)->handle($request));

        $this->assertSame(525000, Entry::find('listings-harbour-view')->get('price'));
    }

    public function test_a_csv_row_created_since_the_card_refuses_the_import(): void
    {
        $this->listing('harbour-view', ['mls' => 'A100']);
        $this->attachFile('listings.csv', "mls,title,price\nA100,Harbour View,525000\nA200,Garden Suite,1\n", id: 'csv-1');
        $arguments = ['attachment_id' => 'csv-1', 'collection' => 'listings', 'mapping' => [['column' => 'mls', 'field' => 'mls'], ['column' => 'title', 'field' => 'title'], ['column' => 'price', 'field' => 'price']], 'match_by' => 'mls'];
        $request = new Request($arguments, 'call-csv');
        $user = $this->lister();

        $this->as($user, fn () => (new ImportCsv)->shouldRequestApproval($request));
        $this->listing('garden-suite', ['mls' => 'A200']);

        $result = json_decode($this->as($user, fn () => (new ImportCsv)->handle($request)), true);

        $this->assertStringContainsString('This changed since you approved it', $result['error']);
        $this->assertSame(100000, Entry::find('listings-harbour-view')->get('price'));
    }

    public function test_adding_a_set_runs_after_approval(): void
    {
        $this->listing('harbour-view', ['story' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro.']]]]]);
        $request = new Request(['entry' => 'harbour-view', 'sets' => [['field' => 'story', 'action' => 'add', 'type' => 'quote', 'values' => [['handle' => 'text', 'value' => 'New']]]]], 'call-add-set');
        $user = $this->lister();

        $this->as($user, fn () => (new UpdateEntry)->shouldRequestApproval($request));
        $result = json_decode($this->as($user, fn () => (new UpdateEntry)->handle($request)), true);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame('New', Entry::find('listings-harbour-view')->get('story')[1]['attrs']['values']['text']);
    }

    public function test_publishing_an_entry_edited_since_the_card_is_refused(): void
    {
        $this->listing('harbour-view', published: false);
        $this->listing('garden-suite', published: false);
        $request = new Request(['entries' => ['harbour-view', 'garden-suite']], 'call-pub-drift');
        $user = $this->staff('super', super: true);

        $this->as($user, fn () => (new PublishEntries)->shouldRequestApproval($request));
        // One of them is published elsewhere; the rest of the plan still applies, so only the fingerprint can stop it.
        Entry::find('listings-garden-suite')->published(true)->save();

        $result = json_decode($this->as($user, fn () => (new PublishEntries)->handle($request)), true);

        $this->assertStringContainsString('This changed since you approved it', $result['error']);
        $this->assertFalse(Entry::find('listings-harbour-view')->published());
    }

    public function test_two_approved_changes_to_different_fields_of_one_entry_both_run(): void
    {
        $this->listing('harbour-view');
        $user = $this->lister();
        $price = new Request(['entry' => 'harbour-view', 'fields' => [['handle' => 'price', 'value' => '525000']]], 'call-price');
        $summary = new Request(['entry' => 'harbour-view', 'fields' => [['handle' => 'summary', 'value' => 'Lovely']]], 'call-summary');

        // Both cards are shown, then both approved together.
        $this->as($user, fn () => (new UpdateEntry)->shouldRequestApproval($price));
        $this->as($user, fn () => (new UpdateEntry)->shouldRequestApproval($summary));
        $this->as($user, fn () => (new UpdateEntry)->handle($price));
        $result = json_decode($this->as($user, fn () => (new UpdateEntry)->handle($summary)), true);

        $this->assertArrayNotHasKey('error', $result);
        $this->assertSame(525000, Entry::find('listings-harbour-view')->get('price'));
        $this->assertSame('Lovely', Entry::find('listings-harbour-view')->get('summary'));
    }

    public function test_in_the_chat_a_field_edited_after_the_card_stops_the_approved_update(): void
    {
        Converse::agent('test-bot', TestAgent::class)->connections(['cp']);
        config(['statamic-converse.bot' => 'test-bot']);
        TestAgent::fake([new ToolCall('call-1', 'update_entry_fields', ['entry' => 'harbour-view', 'fields' => [['handle' => 'price', 'value' => '525000']]]), 'Done.']);
        $this->listing('harbour-view');
        $user = $this->lister();

        $thread = $this->ask($user, 'Set the price to 525000');
        $this->assertStringContainsString('Price: 100,000 → 525,000', $this->cards()[0]);
        Entry::find('listings-harbour-view')->set('price', 450000)->save();
        $this->answer($user, $thread, approve: true);

        $this->assertStringContainsString('This changed since you approved it', $this->toolResult()['error']);
        $this->assertSame(450000, Entry::find('listings-harbour-view')->get('price'));
    }
}
