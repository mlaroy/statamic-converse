<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\FreshStatamic;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\GetEntry;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Jobs\RunWebTurn;
use Mockery;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;

/**
 * The bot must see the fields an entry has now: empty ones too, and ones
 * added to a blueprint while the queue worker was running.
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

    private function job(string $class): JobProcessing
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn($class);
        $job->shouldIgnoreMissing();

        return new JobProcessing('database', $job);
    }

    public function test_a_converse_job_on_a_worker_sees_a_blueprint_edited_after_the_worker_started(): void
    {
        request()->server->set('argv', ['artisan', 'queue:work']);
        $this->assertFalse(Collection::find('listings')->entryBlueprint()->hasField('hero_caption'));

        $path = $this->blueprints.'/collections/listings/listing.yaml';
        file_put_contents($path, str_replace(
            '          - { handle: hero, field: { type: assets, display: Hero, container: assets, max_files: 1 } }',
            "          - { handle: hero, field: { type: assets, display: Hero, container: assets, max_files: 1 } }\n          - { handle: hero_caption, field: { type: text, display: 'Hero caption' } }",
            file_get_contents($path),
        ));

        // Statamic's in-memory cache still has the old blueprint...
        $this->assertFalse(Collection::find('listings')->entryBlueprint()->hasField('hero_caption'));

        // ...other jobs leave it alone, and a Converse job starts fresh.
        event($this->job('App\\Jobs\\SomethingElse'));
        $this->assertFalse(Collection::find('listings')->entryBlueprint()->hasField('hero_caption'));

        event($this->job(RunWebTurn::class));
        $this->assertTrue(Collection::find('listings')->entryBlueprint()->hasField('hero_caption'));
    }

    public function test_outside_a_worker_nothing_is_reset(): void
    {
        Blink::store('test')->put('kept', true);

        FreshStatamic::handle($this->job(RunWebTurn::class));

        $this->assertTrue(Blink::store('test')->get('kept'));
    }
}
