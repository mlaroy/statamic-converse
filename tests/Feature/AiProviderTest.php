<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\AiProvider;
use Cascadia\StatamicConverse\Tests\TestCase;

/**
 * laravel/ai defaults to OpenAI, so the bot picks the provider whose key is set.
 */
class AiProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (AiProvider::AUTO_DETECT as $provider) {
            config(["ai.providers.{$provider}.key" => null]);
        }
    }

    public function test_it_uses_the_configured_provider(): void
    {
        config(['statamic-converse.provider' => 'gemini', 'ai.providers.anthropic.key' => 'test']);

        $this->assertSame('gemini', AiProvider::resolve());
    }

    public function test_it_picks_anthropic_when_only_an_anthropic_key_is_set(): void
    {
        config(['ai.providers.anthropic.key' => 'test']);

        $this->assertSame('anthropic', AiProvider::resolve());
    }

    public function test_it_prefers_anthropic_then_openai(): void
    {
        config(['ai.providers.openai.key' => 'test', 'ai.providers.gemini.key' => 'test']);

        $this->assertSame('openai', AiProvider::resolve());
    }

    public function test_it_falls_back_to_laravel_ai_default_without_any_key(): void
    {
        $this->assertNull(AiProvider::resolve());
    }
}
