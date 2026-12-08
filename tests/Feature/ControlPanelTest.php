<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Http\Middleware\CanUseConverseAssistant;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use Laravel\Converse\Facades\Converse;
use Statamic\Auth\Permissions;
use Statamic\Facades\Permission;
use Statamic\Facades\User;

/**
 * CP > Tools > Assistant and the chat endpoints behind it.
 */
class ControlPanelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Converse::agent('test-bot', TestAgent::class)->connections(['cp', 'terminal']);
        config(['statamic-converse.bot' => 'test-bot']);
    }

    private function superUser()
    {
        return User::make()->id('cp-super')->email('super@example.com')->makeSuper();
    }

    public function test_a_permitted_user_gets_the_chat_page(): void
    {
        $this->actingAs($this->superUser())
            ->get(cp_route('converse.assistant'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('statamic-converse::Assistant', false)
                ->has('chat')
                ->where('problem', null)
                ->has('newChatUrl'));
    }

    public function test_without_a_bot_the_page_explains_what_to_do(): void
    {
        config(['statamic-converse.bot' => null]);

        $this->actingAs($this->superUser())
            ->get(cp_route('converse.assistant'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('chat', null)
                ->where('problem', fn ($problem) => str_contains($problem, 'STATAMIC_CONVERSE_BOT')));
    }

    public function test_users_without_the_permission_get_no_chat(): void
    {
        $user = $this->staff('cp-only', ['access cp']);

        $this->actingAs($user)->get(cp_route('converse.assistant'))->assertForbidden();
        $this->actingAs($user)->postJson('/converse/test-bot/cp', [])->assertForbidden();
    }

    public function test_guests_cannot_reach_the_page_or_the_endpoints(): void
    {
        $this->get(cp_route('converse.assistant'))->assertRedirect();
        $this->postJson('/converse/test-bot/cp', [])->assertUnauthorized();
    }

    public function test_the_cp_connection_uses_the_addons_middleware_not_statamics_cp_group(): void
    {
        $connection = config('converse.connections.cp');

        $this->assertSame('web', $connection['driver']);
        $this->assertSame(['web', 'auth', CanUseConverseAssistant::class], $connection['middleware']);
    }

    public function test_the_permission_exists(): void
    {
        app(Permissions::class)->boot();

        $this->assertNotNull(Permission::get('use converse assistant'));
    }

    public function test_a_permitted_user_can_send_a_message_and_get_a_reply(): void
    {
        TestAgent::fake(['Nothing needs publishing.']);
        $user = $this->superUser();

        $chat = $this->actingAs($user)->get(cp_route('converse.assistant'))->viewData('page')['props']['chat'];

        // A real chat request is a fresh request: nothing the CP page shared may leak into it.
        Inertia::flushShared();

        $this->actingAs($user)
            ->withHeaders(['Accept' => 'text/event-stream'])
            ->post('/converse/test-bot/cp', [
                'threadId' => $chat['threadId'] ?? $chat['thread']['id'] ?? null,
                'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Anything to publish?']]]],
            ])
            ->assertSuccessful();

        TestAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Anything to publish?'));
    }

    public function test_the_nav_label_is_configurable(): void
    {
        config(['statamic-converse.nav_label' => 'Site helper']);

        $this->actingAs($this->superUser())
            ->get(cp_route('converse.assistant'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('title', 'Site helper'));
    }
}
