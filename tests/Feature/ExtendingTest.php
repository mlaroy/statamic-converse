<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Fixtures\RenameEntry;
use Cascadia\StatamicConverse\Tests\Fixtures\SiteAgent;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\GetEntry;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Toolset;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Thread;
use Laravel\Converse\User as ConverseUser;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\Entry;

/**
 * How sites and tool packs add tools.
 */
class ExtendingTest extends TestCase
{
    public function test_the_registry_has_the_basic_tools_and_takes_more_from_other_packages(): void
    {
        $registry = app(ToolRegistry::class);

        $this->assertSame([SearchEntries::class, GetEntry::class, PublishEntries::class, UnpublishEntries::class], $registry->classes());

        $registry->register(RenameEntry::class);

        $this->assertContains(RenameEntry::class, array_map(fn ($tool) => $tool::class, iterator_to_array((new TestAgent)->tools())));
    }

    public function test_config_can_drop_a_basic_tool(): void
    {
        config(['statamic-converse.tools' => [SearchEntries::class, GetEntry::class]]);

        $this->assertSame([SearchEntries::class, GetEntry::class], app(ToolRegistry::class)->classes());
    }

    public function test_the_make_command_scaffolds_a_write_tool(): void
    {
        $path = app_path('Ai/Tools/UpdateEntryTitle.php');
        File::delete($path);

        $this->artisan('make:converse-tool', ['name' => 'UpdateEntryTitle'])->assertSuccessful();

        $this->assertFileExists($path);
        $contents = File::get($path);
        $this->assertStringContainsString('namespace App\Ai\Tools;', $contents);
        $this->assertStringContainsString('class UpdateEntryTitle extends WriteTool', $contents);
        $this->assertStringContainsString('$this->approvedPlanProblem($request, $plan)', $contents);

        File::delete($path);
    }

    /**
     * A tool made by make:converse-tool, loaded from the file it wrote.
     *
     * @param  array<string, mixed>  $options
     */
    private function generated(string $name, array $options = []): string
    {
        $class = "App\\Ai\\Tools\\{$name}";

        if (! class_exists($class, false)) {
            $path = app_path("Ai/Tools/{$name}.php");
            File::delete($path);

            $this->artisan('make:converse-tool', ['name' => $name, ...$options])->assertSuccessful();

            require $path;
            File::delete($path);
        }

        return $class;
    }

    /**
     * A bot whose agent adds the generated tool straight to tools(), as the
     * README shows, and a model that calls it once.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function botWith(string $tool, array $arguments): void
    {
        SiteAgent::$tools = [$tool];
        Converse::agent('site-bot', SiteAgent::class)->connections(['cp']);
        config(['statamic-converse.bot' => 'site-bot']);
        SiteAgent::fake([new ToolCall('call-1', class_basename($tool), $arguments), 'Done.']);
    }

    /**
     * Send a message in the control panel chat. Returns the thread id.
     */
    private function ask(StatamicUser $user, string $message): string
    {
        $thread = $this->actingAs($user)->get(cp_route('converse.assistant'))->viewData('page')['props']['chat']['threadId'];

        Inertia::flushShared();
        $this->actingAs($user)->withHeaders(['Accept' => 'text/event-stream'])->post('/converse/site-bot/cp', [
            'threadId' => $thread,
            'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => $message]]]],
        ])->assertSuccessful();

        return $thread;
    }

    private function answer(StatamicUser $user, string $thread, bool $approve): void
    {
        Inertia::flushShared();

        $this->actingAs($user)->withHeaders(['Accept' => 'text/event-stream'])->post('/converse/site-bot/cp', [
            'threadId' => $thread,
            'resume' => [['interruptId' => 'call-1', 'status' => 'resolved', 'payload' => ['approved' => $approve]]],
        ])->assertSuccessful();
    }

    /**
     * What the person saw on approval cards in this chat.
     *
     * @return array<int, string>
     */
    private function cards(): array
    {
        return $this->events('RUN_FINISHED')
            ->flatMap(fn (array $event) => $event['outcome']['interrupts'] ?? [])
            ->pluck('message')
            ->all();
    }

    /**
     * What the tool told the model.
     */
    private function toolResult(): array
    {
        return json_decode($this->events('TOOL_CALL_RESULT')->sole()['content'], true);
    }

    private function events(string $type)
    {
        return DB::table('converse_thread_events')->orderBy('sequence')->pluck('payload')
            ->map(fn (string $payload) => json_decode($payload, true))
            ->where('type', $type)
            ->values();
    }

    private function editor(): StatamicUser
    {
        return $this->staff('editor', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries']);
    }

    public function test_a_generated_tool_in_an_agents_own_tools_asks_first_and_runs_as_the_person(): void
    {
        $this->entry('pages', 'about');
        $editor = $this->editor();
        $this->botWith($this->generated('SetEntryTitle'), ['entry' => 'about', 'value' => 'About us']);

        $thread = $this->ask($editor, 'Rename about to About us');

        $this->assertSame(['Change the title of About [pages]: "About" → "About us"'], $this->cards());
        $this->assertSame('About', Entry::find('pages-about')->get('title'));

        $this->answer($editor, $thread, approve: true);

        $this->assertSame('About us', Entry::find('pages-about')->get('title'));
        $this->assertSame('editor', Entry::find('pages-about')->get('updated_by'));
        $this->assertSame('saved', $this->toolResult()['saved_as']);
    }

    public function test_a_generated_tool_refuses_someone_who_cant_edit_without_showing_a_card(): void
    {
        $this->entry('pages', 'about');
        $viewer = $this->staff('viewer', ['access cp', 'use converse assistant', 'view pages entries']);
        $this->botWith($this->generated('SetEntryTitle'), ['entry' => 'about', 'value' => 'About us']);

        $this->ask($viewer, 'Rename about to About us');

        $this->assertSame([], $this->cards());
        $this->assertStringContainsString("doesn't have permission to edit \"About\"", $this->toolResult()['error']);
        $this->assertSame('About', Entry::find('pages-about')->get('title'));
    }

    public function test_a_generated_tool_refuses_when_the_entry_changed_after_the_card(): void
    {
        $this->entry('pages', 'about');
        $editor = $this->editor();
        $this->botWith($this->generated('SetEntryTitle'), ['entry' => 'about', 'value' => 'About us']);

        $thread = $this->ask($editor, 'Rename about to About us');
        Entry::find('pages-about')->set('title', 'About the team')->save();
        $this->answer($editor, $thread, approve: true);

        $this->assertStringContainsString('This changed since you approved it', $this->toolResult()['error']);
        $this->assertSame('About the team', Entry::find('pages-about')->get('title'));
    }

    public function test_a_generated_write_tool_isnt_offered_on_a_scheduled_turn(): void
    {
        $this->staff('editor-1', ['access cp', 'use converse assistant'], super: true);
        $write = new ($this->generated('SetEntryTitle'));
        $read = new ($this->generated('LatestEntries', ['--read' => true]));

        // Converse runs schedules and $thread->prompt() as an anonymous user,
        // and drops an agent's tools whose shouldRegister() says no.
        $scheduled = new Thread('cp', 'Statamic\\Auth\\File\\User:editor-1', 'test-thread', ConverseUser::anonymous(), directMessage: true);
        $asked = new Thread('cp', 'Statamic\\Auth\\File\\User:editor-1', 'test-thread', new ConverseUser('editor-1'), directMessage: true);

        $this->assertFalse(Toolset::registers($write, $scheduled));
        $this->assertTrue(Toolset::registers($write, $asked));
        $this->assertTrue(Toolset::registers($read, $scheduled));
    }

    public function test_the_read_only_stub_makes_a_tool_that_only_sees_viewable_entries(): void
    {
        $this->entry('pages', 'about');
        $this->entry('articles', 'secret-plans');
        $viewer = $this->staff('viewer', ['access cp', 'use converse assistant', 'view pages entries']);
        $class = $this->generated('LatestEntries', ['--read' => true]);

        $result = json_decode($this->as($viewer, fn () => (new $class)->handle(new Request([]))), true);

        $this->assertNotInstanceOf(Approvable::class, new $class);
        $this->assertSame(['pages-about'], array_column($result['entries'], 'id'));
    }
}
