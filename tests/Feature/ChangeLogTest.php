<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use App\Ai\Tools\RetitleEntry;
use Cascadia\StatamicConverse\ChangeLog\ChangeRecord;
use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Cascadia\StatamicConverse\Support\FreshStatamic;
use Cascadia\StatamicConverse\Tests\Concerns\RunsChats;
use Cascadia\StatamicConverse\Tests\Fixtures\SiteAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Converse\Facades\Converse;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\User;

/**
 * Pro: every approved or rejected write tool call is recorded once, from
 * the request to the decision, whatever the tool and the channel.
 */
class ChangeLogTest extends TestCase
{
    use RunsChats;

    protected ?string $edition = 'pro';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpChats();
    }

    private function editor(string $id = 'editor')
    {
        return $this->staff($id, ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'publish pages entries']);
    }

    public function test_the_request_is_recorded_as_pending_with_the_planned_change(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->editor();
        $this->modelCalls('publish_entries', ['entries' => ['about']]);

        $this->terminal('Publish about', 'editor');

        $record = ChangeRecord::sole();
        $this->assertSame('pending', $record->outcome);
        $this->assertSame('publish_entries', $record->tool);
        $this->assertSame('call-1', $record->tool_call_id);
        $this->assertSame('terminal', $record->channel);
        $this->assertSame('editor', $record->requested_by);
        $this->assertSame('editor', $record->requested_by_name);
        $this->assertStringContainsString('About [pages] (draft → published)', $record->summary);
        $this->assertSame(['entries' => ['about']], $record->arguments);
        $this->assertSame('pages-about', $record->entries[0]['id']);
        $this->assertSame(['published' => false], $record->entries[0]['before']);
        $this->assertSame(['published' => true], $record->entries[0]['after']);
        $this->assertNull($record->decided_at);
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_an_approved_change_records_who_approved_and_the_before_and_after_values(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->editor();
        $this->modelCalls('publish_entries', ['entries' => ['about']]);

        $thread = $this->terminal('Publish about', 'editor');
        $this->terminal('yes', 'editor', $thread);

        $record = ChangeRecord::sole();
        $this->assertTrue(Entry::find('pages-about')->published());
        $this->assertSame('approved', $record->outcome);
        $this->assertSame('editor', $record->decided_by);
        $this->assertNotNull($record->decided_at);
        $this->assertNull($record->error);
        $this->assertCount(1, $record->entries);
        $this->assertSame('About', $record->entries[0]['title']);
        $this->assertSame('pages', $record->entries[0]['collection']);
        $this->assertSame('saved', $record->entries[0]['saved_as']);
        // updated_by changes on every save and isn't part of the change.
        $this->assertSame(['published' => false], $record->entries[0]['before']);
        $this->assertSame(['published' => true], $record->entries[0]['after']);
    }

    public function test_a_rejected_change_records_who_rejected_it_and_keeps_what_it_would_have_done(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->editor();
        $this->modelCalls('publish_entries', ['entries' => ['about']]);

        $thread = $this->terminal('Publish about', 'editor');
        $this->terminal('no', 'editor', $thread);

        $record = ChangeRecord::sole();
        $this->assertFalse(Entry::find('pages-about')->published());
        $this->assertSame('rejected', $record->outcome);
        $this->assertSame('editor', $record->decided_by);
        $this->assertNotNull($record->decided_at);
        $this->assertSame(['published' => true], $record->entries[0]['after']);
    }

    public function test_the_control_panel_chat_is_recorded_as_the_cp_channel(): void
    {
        $this->entry('pages', 'about', published: false);
        $user = $this->editor();
        $this->modelCalls('publish_entries', ['entries' => ['about']]);

        $this->inTheControlPanel($user, 'Publish about', approve: true);

        $record = ChangeRecord::sole();
        $this->assertSame('cp', $record->channel);
        $this->assertSame('approved', $record->outcome);
        $this->assertSame('editor', $record->requested_by);
        $this->assertSame('editor', $record->decided_by);
        $this->assertTrue(Entry::find('pages-about')->published());
    }

    public function test_a_sites_own_write_tool_is_recorded_without_any_code_of_its_own(): void
    {
        $this->entry('pages', 'about');
        $this->editor();
        $this->modelCalls('RenameEntry', ['entry' => 'about', 'title' => 'About us']);

        $thread = $this->terminal('Rename about', 'editor');
        $this->terminal('yes', 'editor', $thread);

        $record = ChangeRecord::sole();
        $this->assertSame('RenameEntry', $record->tool);
        $this->assertSame('approved', $record->outcome);
        $this->assertSame(['title' => 'About'], $record->entries[0]['before']);
        $this->assertSame(['title' => 'About us'], $record->entries[0]['after']);
    }

    public function test_a_tool_from_make_converse_tool_in_an_agents_own_tools_is_recorded(): void
    {
        $this->entry('pages', 'about');
        $this->editor();

        if (! class_exists(RetitleEntry::class, false)) {
            $path = app_path('Ai/Tools/RetitleEntry.php');
            File::delete($path);
            $this->artisan('make:converse-tool', ['name' => 'RetitleEntry'])->assertSuccessful();
            require $path;
            File::delete($path);
        }

        // Added straight to the agent's tools(), as the README shows.
        SiteAgent::$tools = [RetitleEntry::class];
        Converse::agent('site-bot', SiteAgent::class)->connections(['terminal']);
        SiteAgent::fake([new ToolCall('call-1', 'RetitleEntry', ['entry' => 'about', 'value' => 'About us']), 'Done.']);

        $thread = (string) Str::uuid();
        $this->artisan('converse:chat', ['bot' => 'site-bot', 'prompt' => 'Rename about', '--thread' => $thread, '--user' => 'editor'])->run();
        $this->artisan('converse:chat', ['bot' => 'site-bot', 'prompt' => 'yes', '--thread' => $thread, '--user' => 'editor'])->run();

        $record = ChangeRecord::sole();
        $this->assertSame('RetitleEntry', $record->tool);
        $this->assertSame('approved', $record->outcome);
        $this->assertSame('Change the title of About [pages]: "About" → "About us"', $record->summary);
        $this->assertSame(['title' => 'About'], $record->entries[0]['before']);
        $this->assertSame(['title' => 'About us'], $record->entries[0]['after']);
        $this->assertSame('About us', Entry::find('pages-about')->get('title'));
    }

    public function test_a_failed_change_keeps_a_plain_message_and_reports_the_details(): void
    {
        $this->entry('pages', 'about');
        $this->editor();
        $this->modelCalls('RenameEntry', ['entry' => 'about', 'title' => 'explode']);
        $reported = [];
        app(ExceptionHandler::class)->reportable(function (\Throwable $e) use (&$reported) {
            $reported[] = $e->getMessage();
        });

        $thread = $this->terminal('Rename about', 'editor');
        $this->terminal('yes', 'editor', $thread);

        $record = ChangeRecord::sole();
        $this->assertStringNotContainsString('/var/secret', (string) $record->error);
        $this->assertStringContainsString("details are in the site's log", (string) $record->error);
        $this->assertContains('Disk full at /var/secret/path', $reported);
    }

    public function test_a_change_refused_when_it_runs_after_approval_keeps_the_reason(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->staff('editor', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'publish pages entries', 'view articles entries']);
        $this->modelCalls('publish_entries', ['entries' => ['about']]);

        $thread = $this->terminal('Publish about', 'editor');
        // Before the answer, a second "about" they can see makes the request ambiguous.
        $this->entry('articles', 'about', published: false);
        $this->terminal('yes', 'editor', $thread);

        $record = ChangeRecord::sole();
        $this->assertFalse(Entry::find('pages-about')->published());
        $this->assertSame('approved', $record->outcome);
        $this->assertSame('editor', $record->decided_by);
        $this->assertStringContainsString('[about] matches 2 entries', (string) $record->error);
        $this->assertStringContainsString('Nothing was changed', (string) $record->error);
    }

    public function test_the_change_log_names_people_without_their_email(): void
    {
        $user = User::make()->id('nameless')->email('private@example.com');
        $name = \Closure::bind(fn ($user) => $this->name($user), app(ChangeRecorder::class), ChangeRecorder::class);

        $this->assertSame('user nameless', $name($user));
    }

    public function test_each_worker_job_starts_without_leftover_running_changes(): void
    {
        $recorder = app(ChangeRecorder::class);
        $running = \Closure::bind(fn (?array $set = null) => $set === null ? $this->running : $this->running = $set, $recorder, $recorder::class);
        $running(['stale' => ['tool' => 'x', 'arguments' => [], 'entries' => [], 'seen' => []]]);

        FreshStatamic::reset();

        $this->assertSame([], $running());
    }

    public function test_a_request_refused_without_a_card_isnt_recorded(): void
    {
        $this->editor();
        $this->modelCalls('publish_entries', ['entries' => ['no-such-page']]);

        $this->terminal('Publish no-such-page', 'editor');

        $this->assertSame(0, ChangeRecord::count());
    }

    public function test_a_working_copy_is_recorded_as_one(): void
    {
        config(['statamic.revisions.enabled' => true, 'statamic.revisions.path' => sys_get_temp_dir().'/statamic-converse-revisions', 'statamic-converse.revisions' => 'working_copy']);
        Collection::find('pages')->revisionsEnabled(true)->save();
        $this->entry('pages', 'about');
        $this->staff('super', super: true);
        $this->modelCalls('RenameEntry', ['entry' => 'about', 'title' => 'New']);

        $thread = $this->terminal('Rename about', 'super');
        $this->terminal('yes', 'super', $thread);

        $record = ChangeRecord::sole();
        $this->assertSame('working_copy', $record->entries[0]['saved_as']);
        $this->assertSame(['title' => 'About'], $record->entries[0]['before']);
        $this->assertSame(['title' => 'New'], $record->entries[0]['after']);
        $this->assertTrue(Entry::find('pages-about')->hasWorkingCopy());
    }

    public function test_a_change_without_permission_gets_no_card_and_no_record(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->staff('viewer', ['access cp', 'use converse assistant', 'view pages entries']);
        $this->modelCalls('publish_entries', ['entries' => ['about']]);

        $this->terminal('Publish about', 'viewer');

        $this->assertSame(0, ChangeRecord::count());
        $this->assertFalse(Entry::find('pages-about')->published());
    }

    public function test_read_tools_are_not_recorded(): void
    {
        $this->entry('pages', 'about');
        $this->editor();
        $this->modelCalls('search_entries', ['query' => 'about']);

        $this->terminal('Find about', 'editor');

        $this->assertSame(0, ChangeRecord::count());
    }

    public function test_a_broken_change_record_never_stops_the_change(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->editor();
        $this->modelCalls('publish_entries', ['entries' => ['about']]);
        Schema::drop('statamic_converse_changes');

        $thread = $this->terminal('Publish about', 'editor');
        $this->terminal('yes', 'editor', $thread);

        $this->assertTrue(Entry::find('pages-about')->published());
    }

    public function test_long_values_are_noted_rather_than_kept(): void
    {
        $this->entry('pages', 'about');
        $this->editor();
        $this->modelCalls('RenameEntry', ['entry' => 'about', 'title' => str_repeat('a', 10050)]);

        $thread = $this->terminal('Rename about', 'editor');
        $this->terminal('yes', 'editor', $thread);

        $this->assertStringStartsWith('(too long to keep here', ChangeRecord::sole()->entries[0]['after']['title']);
    }
}
