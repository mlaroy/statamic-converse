<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\Edition;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\GetEntry;
use Laravel\Ai\Tools\Request;

/**
 * The bot must see the fields an entry has now, empty ones too. (Blueprints
 * edited while a worker runs: WorkerFreshnessTest.)
 */
class FreshFieldsTest extends TestCase
{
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

    public function test_get_entry_lists_every_blueprint_field_including_empty_ones(): void
    {
        $this->listing('harbour-view', ['photos' => ['listings/one.jpg']]);

        $result = json_decode($this->as($this->lister(), fn () => (new GetEntry)->handle(new Request(['entry' => 'harbour-view']))), true);
        $fields = collect($result['fields'])->keyBy('handle');

        $this->assertArrayNotHasKey('hero', $result['data']);
        $this->assertSame(['handle' => 'hero', 'type' => 'assets', 'empty' => true, 'assistant_can_set' => true], $fields['hero']);
        $this->assertFalse($fields['photos']['empty']);
        $this->assertFalse($fields['slug']['empty']);
        $this->assertFalse($fields['extras']['assistant_can_set']);
        $this->assertSame('with tag_entries, or as a CSV import column', $fields['tags']['assistant_can_set']);
    }

    public function test_get_entry_shows_bard_as_text_with_each_set_in_place(): void
    {
        $this->listing('harbour-view', ['story' => [
            ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'The house']]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Bright and '], ['type' => 'text', 'marks' => [['type' => 'bold']], 'text' => 'warm'], ['type' => 'text', 'text' => '.']]],
            ['type' => 'set', 'attrs' => ['id' => 'abc123', 'values' => ['type' => 'quote', 'text' => 'We loved it', 'nested' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Inner words']]]], 'rows' => [['a' => 1], ['a' => 2]]]]],
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'The end.']]],
        ]]);

        $story = json_decode($this->as($this->lister(), fn () => (new GetEntry)->handle(new Request(['entry' => 'harbour-view']))), true)['data']['story'];

        $this->assertSame(implode("\n", [
            '## The house',
            '',
            'Bright and warm.',
            '',
            '[set: quote "Quote" id=abc123]',
            'text: We loved it',
            'nested: rich text, 1 block: "Inner words"',
            'rows: 2 items',
            '[/set]',
            '',
            'The end.',
        ]), $story);
    }

    public function test_free_sites_get_bard_as_stored(): void
    {
        config(['statamic.editions.addons.'.Edition::PACKAGE => 'free']);
        $value = [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hi']]]];
        $this->listing('harbour-view', ['story' => $value]);

        $data = json_decode($this->as($this->lister(), fn () => (new GetEntry)->handle(new Request(['entry' => 'harbour-view']))), true)['data'];

        $this->assertSame($value, $data['story']);
    }
}
