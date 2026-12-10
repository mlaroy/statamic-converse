<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Concerns\RunsChats;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Usage\Caps;
use Cascadia\StatamicConverse\Usage\EnforceSpendingCaps;
use Cascadia\StatamicConverse\Usage\Prices;
use Cascadia\StatamicConverse\Usage\UsageRecord;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Laravel\Ai\Responses\Data\Meta;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\TextResponse;
use Laravel\Converse\Facades\Converse;
use Statamic\Facades\Entry;
use Statamic\Facades\Role;

/**
 * Pro: token usage per model call, and monthly spending caps.
 */
class UsageAndCapsTest extends TestCase
{
    use RunsChats;

    protected ?string $edition = 'pro';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpChats();
        Converse::agent('test-bot', TestAgent::class)->connections(['cp', 'terminal'])->middleware(EnforceSpendingCaps::class);
    }

    private function editor(string $id = 'editor')
    {
        return $this->staff($id, ['access cp', 'use converse assistant', 'view pages entries']);
    }

    private function used(string $user, int $tokens, float $cost = 0): void
    {
        UsageRecord::query()->create(['user_id' => $user, 'user_name' => $user, 'channel' => 'cp', 'provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'input_tokens' => $tokens, 'output_tokens' => 0, 'cost' => $cost, 'created_at' => now()]);
    }

    public function test_each_model_call_in_a_chat_is_recorded_for_the_person(): void
    {
        $this->editor();
        TestAgent::fake([new TextResponse('Hello.', new TextUsage(1200, 80, cacheReadInputTokens: 1000, cacheWriteInputTokens: 50), new Meta('anthropic', 'claude-sonnet-5-5'))]);

        $this->terminal('Hi', 'editor');

        // The reply's call; Converse also makes a small call to title the chat.
        $record = UsageRecord::query()->orderBy('id')->firstOrFail();
        $this->assertSame(['editor'], UsageRecord::query()->pluck('user_id')->unique()->values()->all());
        $this->assertSame('editor', $record->user_id);
        $this->assertSame('terminal', $record->channel);
        $this->assertSame(1200, (int) $record->input_tokens);
        $this->assertSame(1000, (int) $record->cached_input_tokens);
        $this->assertSame(50, (int) $record->cache_write_tokens);
        $this->assertSame(80, (int) $record->output_tokens);
    }

    public function test_costs_are_estimated_from_prices_with_cached_input_cheaper(): void
    {
        $this->assertSame(3.0, Prices::cost('claude-sonnet-5-5', 1_000_000, null, null, 0));
        $this->assertSame(0.3 + 15.0, Prices::cost('claude-sonnet-5-5', 1_000_000, 1_000_000, null, 1_000_000));
        $this->assertEqualsWithDelta(0.7, Prices::cost('grok-4.20-non-reasoning-x', 1_000_000, null, null, 1_000_000), 0.0001);
        $this->assertNull(Prices::cost('some-unknown-model', 10, null, null, 10));
    }

    public function test_a_person_over_their_cap_is_stopped_before_the_model_is_called(): void
    {
        config(['statamic-converse.caps.user_tokens' => 1000]);
        $this->editor();
        $this->used('editor', 1000);
        TestAgent::fake(['Should not be said.']);

        $this->artisan('converse:chat', ['bot' => 'test-bot', 'prompt' => 'Hi', '--thread' => 'cap-thread', '--user' => 'editor'])
            ->expectsOutputToContain("You've reached this month's assistant limit")
            ->run();
        $this->assertSame('Jan 1', Caps::resetsOn(Carbon::parse('2026-12-09')));

        TestAgent::assertNeverPrompted();
    }

    public function test_the_site_cap_stops_everyone_and_says_so(): void
    {
        config(['statamic-converse.caps.site_cost' => 1]);
        $this->editor();
        $this->used('someone-else', 10, 1.5);
        TestAgent::fake(['Should not be said.']);

        $this->artisan('converse:chat', ['bot' => 'test-bot', 'prompt' => 'Hi', '--thread' => 'site-cap', '--user' => 'editor'])
            ->expectsOutputToContain("The assistant has reached this site's limit for the month")
            ->run();

        TestAgent::assertNeverPrompted();
    }

    public function test_answering_a_card_still_works_after_the_cap_is_reached(): void
    {
        $this->entry('pages', 'about', published: false);
        $this->staff('editor', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'publish pages entries']);
        $this->modelCalls('publish_entries', ['entries' => ['about']]);

        $thread = $this->terminal('Publish about', 'editor');
        config(['statamic-converse.caps.user_tokens' => 10]);
        $this->used('editor', 50);
        $this->terminal('yes', 'editor', $thread);

        $this->assertTrue(Entry::find('pages-about')->published());
    }

    public function test_a_yes_or_ok_with_no_card_waiting_is_still_capped(): void
    {
        config(['statamic-converse.caps.user_tokens' => 1000]);
        $this->editor();
        $this->used('editor', 1000);
        TestAgent::fake(['Should not be said.']);

        foreach (['ok', 'yes', 'Approve.'] as $reply) {
            $this->artisan('converse:chat', ['bot' => 'test-bot', 'prompt' => $reply, '--thread' => 'no-card', '--user' => 'editor'])
                ->expectsOutputToContain("You've reached this month's assistant limit")
                ->run();
        }

        TestAgent::assertNeverPrompted();
    }

    public function test_answering_a_card_in_the_control_panel_still_works_after_the_cap_is_reached(): void
    {
        $this->entry('pages', 'about', published: false);
        $editor = $this->staff('editor', ['access cp', 'use converse assistant', 'view pages entries', 'edit pages entries', 'publish pages entries']);
        $this->modelCalls('publish_entries', ['entries' => ['about']]);

        $chat = $this->actingAs($editor)->get(cp_route('converse.assistant'))->viewData('page')['props']['chat'];
        $thread = $chat['threadId'] ?? $chat['thread']['id'] ?? null;
        $post = function (array $body) use ($editor, $thread) {
            Inertia::flushShared();

            return $this->actingAs($editor)->withHeaders(['Accept' => 'text/event-stream'])->post('/converse/test-bot/cp', ['threadId' => $thread, ...$body]);
        };

        $post(['messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Publish about']]]]])->assertSuccessful();

        // The cap is reached by the time the person answers the card.
        config(['statamic-converse.caps.user_tokens' => 10]);
        $this->used('editor', 50);

        $post(['resume' => [['interruptId' => 'call-1', 'status' => 'resolved', 'payload' => ['approved' => true]]]])->assertSuccessful();

        $this->assertTrue(Entry::find('pages-about')->published());
    }

    public function test_a_stray_decisions_field_in_the_control_panel_doesnt_skip_the_cap(): void
    {
        config(['statamic-converse.caps.user_tokens' => 10]);
        $editor = $this->editor();
        $this->used('editor', 50);
        TestAgent::fake(['Should not be said.']);

        $this->actingAs($editor)->withHeaders(['Accept' => 'text/event-stream'])->post('/converse/test-bot/cp', [
            'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Hi']]]],
            'decisions' => ['call-1' => true],
        ]);

        TestAgent::assertNeverPrompted();
    }

    public function test_a_heads_up_at_80_percent_comes_once(): void
    {
        config(['statamic-converse.caps.user_tokens' => 1000]);
        $this->editor();
        $this->used('editor', 850);
        TestAgent::fake(['One.', 'Two.']);

        $this->artisan('converse:chat', ['bot' => 'test-bot', 'prompt' => 'Hi', '--thread' => 'warn-1', '--user' => 'editor'])
            ->expectsOutputToContain('85% of this month\'s assistant limit is used')->run();
        $this->artisan('converse:chat', ['bot' => 'test-bot', 'prompt' => 'Hi again', '--thread' => 'warn-2', '--user' => 'editor'])
            ->doesntExpectOutputToContain('assistant limit')->run();
    }

    public function test_role_limits_override_the_default_and_the_most_generous_wins(): void
    {
        // Roles saved here are written to the test app's files, so remove them after.
        Role::make('cap_editor')->save();
        Role::make('cap_admin')->save();

        try {
            config(['statamic-converse.caps.user_tokens' => 100, 'statamic-converse.caps.roles' => ['cap_editor' => ['tokens' => 1000], 'cap_admin' => ['tokens' => null]]]);
            $editor = $this->editor()->assignRole('cap_editor');
            $both = $this->editor('boss')->assignRole('cap_editor')->assignRole('cap_admin');

            $this->assertSame(1000, Caps::userLimits($editor)['tokens']);
            $this->assertNull(Caps::userLimits($both)['tokens']);
            $this->assertSame(100, Caps::userLimits($this->editor('plain'))['tokens']);
        } finally {
            Role::find('cap_editor')?->delete();
            Role::find('cap_admin')?->delete();
        }
    }

    public function test_the_usage_page_needs_its_permission_and_lists_people_with_their_limits(): void
    {
        config(['statamic-converse.caps.user_tokens' => 1000, 'statamic-converse.caps.site_cost' => 10]);
        $this->editor();
        $this->used('editor', 250, 0.5);
        $auditor = $this->staff('auditor', ['access cp', 'use converse assistant', 'view converse usage']);

        $this->actingAs($this->editor())->get(cp_route('converse.usage'))->assertForbidden();

        $this->actingAs($auditor)->get(cp_route('converse.usage'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('statamic-converse::Usage', false)
                ->where('site.tokens', 250)
                ->where('site.limit', '$10.00')
                ->where('site.percent', 5)
                ->where('people.0.name', 'editor')
                ->where('people.0.limit', '1,000 tokens')
                ->where('people.0.percent', 25));
    }

    public function test_the_assistant_page_shows_each_person_their_share_of_the_limit(): void
    {
        config(['statamic-converse.caps.user_tokens' => 1000]);
        $editor = $this->editor();
        $this->used('editor', 120);

        $this->actingAs($editor)->get(cp_route('converse.assistant'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('usageLine', "12% of this month's assistant limit used. It resets on ".Caps::resetsOn().'.')
                ->where('usageUrl', null));
    }
}
