<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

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
        $this->assertSame('use tag_entries', $fields['tags']['assistant_can_set']);
    }
}
