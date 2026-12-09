<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecord;
use Cascadia\StatamicConverse\Support\BardContent;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\Concerns\RunsChats;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\UpdateEntry;
use Cascadia\StatamicConverse\Tools\UpdateGlobals;
use Illuminate\Support\Facades\File;
use Laravel\Ai\Tools\Request;
use Statamic\Facades\Entry;
use Statamic\Facades\GlobalSet;

/**
 * Pro: editing sets inside a Bard field, without touching anything else.
 */
class BardSetsTest extends TestCase
{
    use HasListings;
    use RunsChats;

    protected ?string $edition = 'pro';

    private array $story;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpListings();

        $this->story = [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Intro.']]],
            ['type' => 'set', 'attrs' => ['id' => 'abc123', 'values' => ['type' => 'callout', 'text' => 'Open house Sunday', 'style' => 'info']]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Middle.']]],
            ['type' => 'set', 'attrs' => ['id' => 'q1', 'values' => ['type' => 'quote', 'text' => 'Lovely']]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'End.']]],
        ];

        $this->listing('harbour-view', ['story' => $this->story]);
    }

    protected function tearDown(): void
    {
        $this->tearDownListings();

        parent::tearDown();
    }

    private function sets(array $operations, bool $reason = false): array|string
    {
        $tool = new UpdateEntry;
        $request = new Request(['entry' => 'harbour-view', 'sets' => $operations]);

        return $reason
            ? $this->as($this->lister(), fn () => $tool->shouldRequestApproval($request)->reason)
            : json_decode($this->as($this->lister(), fn () => $tool->handle($request)), true);
    }

    private function story(): array
    {
        return Entry::find('listings-harbour-view')->get('story');
    }

    public function test_a_sets_own_values_change_and_nothing_else_does(): void
    {
        $operation = ['field' => 'story', 'action' => 'update', 'set_id' => 'abc123', 'values' => [['handle' => 'text', 'value' => 'Open house Saturday']]];

        $reason = $this->sets([$operation], true);
        $this->sets([$operation]);

        $this->assertSame("Change 1 field on Harbour View [listings]:\n• Story: Callout set (id abc123): Text: Open house Sunday → Open house Saturday", $reason);
        $story = $this->story();
        $this->assertSame('Open house Saturday', $story[1]['attrs']['values']['text']);
        $this->assertSame('info', $story[1]['attrs']['values']['style']);
        $this->assertSame('abc123', $story[1]['attrs']['id']);
        $this->assertSame($this->story[3], $story[3]);
        $this->assertSame([$this->story[0], $this->story[2], $this->story[4]], [$story[0], $story[2], $story[4]]);
    }

    public function test_a_set_can_be_found_by_its_position_too(): void
    {
        $this->sets([['field' => 'story', 'action' => 'update', 'set_id' => 'set 2', 'values' => [['handle' => 'text', 'value' => 'Just lovely']]]]);

        $this->assertSame('Just lovely', $this->story()[3]['attrs']['values']['text']);
    }

    public function test_a_new_set_is_added_at_a_position_with_validated_values(): void
    {
        $operation = ['field' => 'story', 'action' => 'add', 'type' => 'callout', 'position' => 'after paragraph 2', 'values' => [
            ['handle' => 'text', 'value' => 'Price reduced'],
            ['handle' => 'style', 'value' => 'warning'],
            ['handle' => 'more', 'value' => 'Call **today**.'],
        ]];

        $reason = $this->sets([$operation], true);
        $this->sets([$operation]);

        $this->assertStringContainsString('• Story: Add Callout set after paragraph 2 ("Middle."): Text: Price reduced; Style: Warning; More: 1 block: "Call today."', $reason);
        $story = $this->story();
        $this->assertSame(['paragraph', 'set', 'paragraph', 'callout', 'set', 'paragraph'], array_map(fn ($node) => $node['type'] === 'set' && $node['attrs']['values']['type'] === 'callout' && $node['attrs']['values']['text'] === 'Price reduced' ? 'callout' : $node['type'], $story));
        $this->assertStringStartsWith('set-', $story[3]['attrs']['id']);
        $this->assertSame('Call today.', BardContent::toText($story[3]['attrs']['values']['more']));
    }

    public function test_adding_checks_the_type_the_required_fields_and_the_options(): void
    {
        $this->assertStringContainsString('there\'s no set type "gallery". It allows: quote, callout', $this->sets([['field' => 'story', 'action' => 'add', 'type' => 'gallery']])['error']);
        $this->assertStringContainsString('required', $this->sets([['field' => 'story', 'action' => 'add', 'type' => 'callout', 'values' => [['handle' => 'style', 'value' => 'info']]]])['error']);
        $this->assertStringContainsString('doesn\'t have the option "loud"', $this->sets([['field' => 'story', 'action' => 'add', 'type' => 'callout', 'values' => [['handle' => 'text', 'value' => 'x'], ['handle' => 'style', 'value' => 'loud']]]])['error']);
        $this->assertStringContainsString('"More" doesn\'t offer level 2 headings', $this->sets([['field' => 'story', 'action' => 'add', 'type' => 'callout', 'values' => [['handle' => 'text', 'value' => 'x'], ['handle' => 'more', 'value' => '## Big']]]])['error']);
        $this->assertStringContainsString('no paragraph 9', $this->sets([['field' => 'story', 'action' => 'add', 'type' => 'quote', 'position' => 'after paragraph 9', 'values' => [['handle' => 'text', 'value' => 'x']]]])['error']);
        $this->assertSame($this->story, $this->story());
    }

    public function test_a_set_can_be_removed_or_moved(): void
    {
        $this->assertSame("Change 1 field on Harbour View [listings]:\n• Story: Remove Quote set (id q1)", $this->sets([['field' => 'story', 'action' => 'remove', 'set_id' => 'q1']], true));
        $this->sets([['field' => 'story', 'action' => 'move', 'set_id' => 'abc123', 'position' => 'end']]);
        $this->assertSame(['paragraph', 'paragraph', 'set', 'paragraph', 'set'], array_column($this->story(), 'type'));
        $this->assertSame('abc123', $this->story()[4]['attrs']['id']);

        $this->sets([['field' => 'story', 'action' => 'remove', 'set_id' => 'q1']]);
        $this->assertSame(['paragraph', 'paragraph', 'paragraph', 'set'], array_column($this->story(), 'type'));
    }

    public function test_several_operations_go_in_one_approval(): void
    {
        $reason = $this->sets([
            ['field' => 'story', 'action' => 'update', 'set_id' => 'abc123', 'values' => [['handle' => 'style', 'value' => 'warning']]],
            ['field' => 'story', 'action' => 'move', 'set_id' => 'q1', 'position' => 'start'],
        ], true);

        $this->assertSame("Change 1 field on Harbour View [listings]:\n• Story: Callout set (id abc123): Style: Info → Warning\n• Story: Move Quote set (id q1) at the start", $reason);
    }

    public function test_text_and_sets_of_one_field_cant_change_in_one_request(): void
    {
        $result = json_decode($this->as($this->lister(), fn () => (new UpdateEntry)->handle(new Request([
            'entry' => 'harbour-view',
            'fields' => [['handle' => 'story', 'value' => 'New text', 'mode' => 'append']],
            'sets' => [['field' => 'story', 'action' => 'remove', 'set_id' => 'q1']],
        ]))), true);

        $this->assertStringContainsString('not both in one request', $result['error']);
    }

    public function test_unknown_sets_and_fields_without_sets_are_refused(): void
    {
        $this->assertStringContainsString('there\'s no set "nope"', $this->sets([['field' => 'story', 'action' => 'remove', 'set_id' => 'nope']])['error']);
        $this->assertStringContainsString('"Body" has no sets', $this->sets([['field' => 'body', 'action' => 'remove', 'set_id' => 'x']])['error']);
        $this->assertStringContainsString('"price" isn\'t a Bard field', $this->sets([['field' => 'price', 'action' => 'remove', 'set_id' => 'x']])['error']);
    }

    public function test_globals_can_edit_sets_too(): void
    {
        File::ensureDirectoryExists($this->blueprints.'/globals');
        File::put($this->blueprints.'/globals/site_settings.yaml', "title: 'Site settings'\nfields:\n  - { handle: notice, field: { type: bard, display: Notice, buttons: [bold], sets: { main: { sets: { banner: { display: Banner, fields: [ { handle: text, field: { type: text, display: Text } } ] } } } } } }\n");
        $set = GlobalSet::make('site_settings')->title('Site settings');
        $set->save();
        $set->makeLocalization('default')->data(['notice' => [['type' => 'set', 'attrs' => ['id' => 'b1', 'values' => ['type' => 'banner', 'text' => 'Old']]]]])->save();
        $editor = $this->staff('globals-editor', ['access cp', 'use converse assistant', 'edit site_settings globals']);

        $this->as($editor, fn () => (new UpdateGlobals)->handle(new Request(['globals' => 'site_settings', 'sets' => [['field' => 'notice', 'action' => 'update', 'set_id' => 'b1', 'values' => [['handle' => 'text', 'value' => 'New']]]]])));

        $this->assertSame('New', GlobalSet::findByHandle('site_settings')->inDefaultSite()->get('notice')[0]['attrs']['values']['text']);
    }

    public function test_the_change_log_shows_sets_readably(): void
    {
        $this->setUpChats();
        $this->lister();
        $this->modelCalls('update_entry_fields', ['entry' => 'harbour-view', 'sets' => [['field' => 'story', 'action' => 'update', 'set_id' => 'abc123', 'values' => [['handle' => 'text', 'value' => 'Open house Saturday']]]]]);

        $thread = $this->terminal('Go', 'lister');
        $this->terminal('yes', 'lister', $thread);

        $record = ChangeRecord::sole();
        $this->assertStringContainsString("[set: callout id=abc123]\ntext: Open house Sunday", $record->entries[0]['before']['story']);
        $this->assertStringContainsString("[set: callout id=abc123]\ntext: Open house Saturday", $record->entries[0]['after']['story']);
    }
}
