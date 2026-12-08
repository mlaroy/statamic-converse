<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\ProviderStatus;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Response;
use Inertia\Testing\AssertableInertia;
use Laravel\Ai\Exceptions\InvalidApiKeyException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Converse\Facades\Converse;
use Statamic\Facades\User;

/**
 * Plain-language messages when the chat can't reply: a missing key before
 * anyone types, and the reason for a failed reply afterwards.
 */
class ProviderStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Converse::agent('test-bot', TestAgent::class)->connections(['cp', 'terminal']);
        config(['statamic-converse.bot' => 'test-bot']);
    }

    private function superUser()
    {
        return User::make()->id('status-super')->email('super@example.com')->makeSuper();
    }

    private function editor()
    {
        return $this->staff('status-editor', ['access cp', 'use converse assistant']);
    }

    public function test_without_a_key_super_users_are_told_what_to_set(): void
    {
        config(['ai.providers.openai.key' => null, 'statamic-converse.provider' => null]);

        $this->actingAs($this->superUser())
            ->get(cp_route('converse.assistant'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('chat', null)
                ->where('problem', fn ($problem) => str_contains($problem, 'no API key for OpenAI') && str_contains($problem, 'OPENAI_API_KEY')));
    }

    public function test_without_a_key_editors_are_told_to_ask_an_administrator(): void
    {
        config(['ai.providers.openai.key' => null, 'statamic-converse.provider' => null]);

        $this->actingAs($this->editor())
            ->get(cp_route('converse.assistant'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('problem', fn ($problem) => str_contains($problem, 'Ask your site administrator') && ! str_contains($problem, 'OPENAI_API_KEY')));
    }

    public function test_the_configured_provider_names_its_own_key(): void
    {
        config(['statamic-converse.provider' => 'anthropic', 'ai.providers.anthropic.key' => null]);

        $this->assertStringContainsString('ANTHROPIC_API_KEY', ProviderStatus::setupProblem($this->superUser()));
    }

    public function test_keyless_providers_need_no_key(): void
    {
        config(['statamic-converse.provider' => 'ollama']);

        $this->assertNull(ProviderStatus::setupProblem($this->superUser()));
    }

    public function test_a_rejected_key_is_explained_to_super_users(): void
    {
        ProviderStatus::record(new InvalidApiKeyException('openai', new Response(new Psr7Response(401, [], '{"error":"secret-detail"}'))));

        $this->actingAs($this->superUser())
            ->getJson(cp_route('converse.diagnose'))
            ->assertOk()
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'OpenAI rejected the API key') && ! str_contains($message, 'secret-detail'));
    }

    public function test_editors_get_a_plain_message_without_details(): void
    {
        ProviderStatus::record(RateLimitedException::forProvider('openai'));

        $this->actingAs($this->editor())
            ->getJson(cp_route('converse.diagnose'))
            ->assertOk()
            ->assertJsonPath('message', fn ($message) => str_contains($message, "couldn't reply just now") && ! str_contains($message, 'usage limit'));
    }

    public function test_a_usage_limit_is_explained(): void
    {
        ProviderStatus::record(RateLimitedException::forProvider('openai'));

        $this->assertStringContainsString("OpenAI's usage limit was reached", ProviderStatus::failedReply($this->superUser()));
    }

    public function test_diagnose_needs_the_assistant_permission(): void
    {
        $this->actingAs($this->staff('status-cp-only', ['access cp']))
            ->getJson(cp_route('converse.diagnose'))
            ->assertForbidden();
    }

    public function test_reported_provider_errors_are_recorded(): void
    {
        report(new InvalidApiKeyException('openai', new Response(new Psr7Response(401))));

        $this->assertStringContainsString('OpenAI rejected the API key', ProviderStatus::failedReply($this->superUser()));
    }
}
