<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\FreshStatamic;
use Cascadia\StatamicConverse\Tests\TestCase;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\File;
use Laravel\Converse\Jobs\RunWebTurn;
use Mockery;
use Statamic\Facades\Blink;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;

/**
 * Statamic's per-request cache (Blink) lives as long as the process, and a
 * queue worker never ends. Each Converse job on a worker starts fresh, so a
 * blueprint edited while the worker runs reaches the bot.
 */
class WorkerFreshnessTest extends TestCase
{
    private function job(string $class): JobProcessing
    {
        $job = Mockery::mock(Job::class);
        $job->shouldReceive('resolveName')->andReturn($class);
        $job->shouldIgnoreMissing();

        return new JobProcessing('database', $job);
    }

    public function test_a_converse_job_on_a_worker_sees_a_blueprint_edited_after_the_worker_started(): void
    {
        $directory = sys_get_temp_dir().'/statamic-converse-fresh-'.uniqid();
        File::ensureDirectoryExists($directory.'/collections/pages');
        File::put($directory.'/collections/pages/page.yaml', "title: Page\nfields:\n  - { handle: title, field: { type: text } }\n");
        Blueprint::setDirectory($directory);
        request()->server->set('argv', ['artisan', 'queue:work']);

        $this->assertFalse(Collection::find('pages')->entryBlueprint()->hasField('hero'));

        File::put($directory.'/collections/pages/page.yaml', "title: Page\nfields:\n  - { handle: title, field: { type: text } }\n  - { handle: hero, field: { type: assets } }\n");

        $this->assertFalse(Collection::find('pages')->entryBlueprint()->hasField('hero'));

        event($this->job('App\\Jobs\\SomethingElse'));
        $this->assertFalse(Collection::find('pages')->entryBlueprint()->hasField('hero'));

        event($this->job(RunWebTurn::class));
        $this->assertTrue(Collection::find('pages')->entryBlueprint()->hasField('hero'));

        File::deleteDirectory($directory);
    }

    public function test_outside_a_worker_nothing_is_reset(): void
    {
        Blink::store('test')->put('kept', true);

        FreshStatamic::handle($this->job(RunWebTurn::class));

        $this->assertTrue(Blink::store('test')->get('kept'));
    }
}
