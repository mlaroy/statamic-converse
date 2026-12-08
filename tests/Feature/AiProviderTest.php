<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\AiProvider;
use Cascadia\StatamicConverse\Tests\TestCase;

/**
 * The provider is explicit: STATAMIC_CONVERSE_PROVIDER, or laravel/ai's default.
 */
class AiProviderTest extends TestCase
{
    public function test_it_uses_the_configured_provider(): void
    {
        config(['statamic-converse.provider' => 'anthropic']);

        $this->assertSame('anthropic', AiProvider::resolve());
    }

    public function test_it_leaves_laravel_ai_default_when_empty(): void
    {
        config(['statamic-converse.provider' => null, 'ai.providers.anthropic.key' => 'test']);
        $this->assertNull(AiProvider::resolve());

        config(['statamic-converse.provider' => '  ']);
        $this->assertNull(AiProvider::resolve());
    }
}
