<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\ServiceProvider;
use Cascadia\StatamicConverse\Support\EnvFile;
use Cascadia\StatamicConverse\Tests\TestCase;
use Illuminate\Support\Facades\File;
use Statamic\Facades\Search;

class InstallTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/converse-install-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        File::put($this->dir.'/.env', "APP_NAME=Test\nSTATAMIC_CONVERSE_BOT=old-bot\n");
        $this->app->useEnvironmentPath($this->dir);
        File::delete([base_path('routes/bot.php'), app_path('Ai/Agents/SiteAssistant.php')]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function env(): EnvFile
    {
        return new EnvFile($this->dir.'/.env');
    }

    public function test_it_writes_every_choice_to_env(): void
    {
        $this->artisan('statamic-converse:install')
            ->expectsQuestion('Which AI provider should the assistant use?', 'anthropic')
            ->expectsConfirmation('ANTHROPIC_API_KEY isn\'t set. Add the key to .env now?', 'yes')
            ->expectsQuestion('Paste your ANTHROPIC_API_KEY', 'sk-test-123')
            ->expectsConfirmation('Add the example bot (an "assistant" agent with the add-on\'s tools)?', 'no')
            ->expectsQuestion('Which Converse bot should the control panel chat talk to?', 'helper')
            ->expectsConfirmation('Use the default menu item (Tools → Assistant, with the AI chat icon)?', 'no')
            ->expectsQuestion('Menu label', 'Site helper')
            ->expectsQuestion('Menu icon', 'sparkles')
            ->expectsQuestion('How should the assistant search entries?', '__create')
            ->expectsQuestion('Index name', 'assistant_search')
            ->expectsQuestion('Which collections should it cover?', ['pages'])
            ->expectsQuestion('Which fields hold the readable text?', 'title, content, summary')
            ->expectsConfirmation('Include drafts, so editors can find unpublished entries?', 'yes')
            ->expectsConfirmation('Run the migrations now (conversation and approval tables)?', 'no')
            ->assertSuccessful();

        $env = $this->env();
        $this->assertSame('APP_NAME=Test', explode("\n", File::get($this->dir.'/.env'))[0]);
        $this->assertSame('anthropic', $env->get('STATAMIC_CONVERSE_PROVIDER'));
        $this->assertSame('sk-test-123', $env->get('ANTHROPIC_API_KEY'));
        $this->assertSame('helper', $env->get('STATAMIC_CONVERSE_BOT'));
        $this->assertSame('Site helper', $env->get('STATAMIC_CONVERSE_NAV_LABEL'));
        $this->assertSame('sparkles', $env->get('STATAMIC_CONVERSE_NAV_ICON'));
        $this->assertSame('assistant_search', $env->get('STATAMIC_CONVERSE_SEARCH_INDEX'));
        $this->assertSame('true', $env->get('STATAMIC_CONVERSE_CREATE_INDEX'));
        $this->assertSame('title,content,summary', $env->get('STATAMIC_CONVERSE_INDEX_FIELDS'));
        $this->assertSame('pages', $env->get('STATAMIC_CONVERSE_INDEX_COLLECTIONS'));
        $this->assertTrue(Search::indexes()->has('assistant_search'));
    }

    public function test_choosing_openai_and_defaults_leaves_env_clean(): void
    {
        File::put($this->dir.'/.env', "OPENAI_API_KEY=sk-existing\nSTATAMIC_CONVERSE_PROVIDER=anthropic\nSTATAMIC_CONVERSE_NAV_LABEL=Old\n");

        $this->artisan('statamic-converse:install')
            ->expectsQuestion('Which AI provider should the assistant use?', 'openai')
            ->expectsConfirmation('Add the example bot (an "assistant" agent with the add-on\'s tools)?', 'no')
            ->expectsQuestion('Which Converse bot should the control panel chat talk to?', 'assistant')
            ->expectsConfirmation('Use the default menu item (Tools → Assistant, with the AI chat icon)?', 'yes')
            ->expectsQuestion('How should the assistant search entries?', '__none')
            ->expectsConfirmation('Run the migrations now (conversation and approval tables)?', 'no')
            ->assertSuccessful();

        $env = $this->env();
        $this->assertNull($env->get('STATAMIC_CONVERSE_PROVIDER'));
        $this->assertNull($env->get('STATAMIC_CONVERSE_NAV_LABEL'));
        $this->assertNull($env->get('STATAMIC_CONVERSE_SEARCH_INDEX'));
        $this->assertSame('sk-existing', $env->get('OPENAI_API_KEY'));
    }

    public function test_the_example_bot_is_published_and_chosen(): void
    {
        try {
            $this->artisan('statamic-converse:install')
                ->expectsQuestion('Which AI provider should the assistant use?', 'openai')
                ->expectsConfirmation('OPENAI_API_KEY isn\'t set. Add the key to .env now?', 'no')
                ->expectsConfirmation('Add the example bot (an "assistant" agent with the add-on\'s tools)?', 'yes')
                ->doesntExpectOutputToContain('Which Converse bot')
                ->expectsConfirmation('Use the default menu item (Tools → Assistant, with the AI chat icon)?', 'yes')
                ->expectsQuestion('How should the assistant search entries?', '__none')
                ->expectsConfirmation('Run the migrations now (conversation and approval tables)?', 'no')
                ->assertSuccessful();

            $this->assertSame('assistant', $this->env()->get('STATAMIC_CONVERSE_BOT'));
            $this->assertStringContainsString("'assistant'", File::get(base_path('routes/bot.php')));
            $this->assertStringContainsString('class SiteAssistant', File::get(app_path('Ai/Agents/SiteAssistant.php')));

            // Once it's there, a second run doesn't offer it again.
            $this->artisan('statamic-converse:install')
                ->expectsQuestion('Which AI provider should the assistant use?', 'openai')
                ->expectsConfirmation('OPENAI_API_KEY isn\'t set. Add the key to .env now?', 'no')
                ->expectsQuestion('Which Converse bot should the control panel chat talk to?', 'assistant')
                ->expectsConfirmation('Use the default menu item (Tools → Assistant, with the AI chat icon)?', 'yes')
                ->expectsQuestion('How should the assistant search entries?', '__none')
                ->expectsConfirmation('Run the migrations now (conversation and approval tables)?', 'no')
                ->assertSuccessful();
        } finally {
            File::delete([base_path('routes/bot.php'), app_path('Ai/Agents/SiteAssistant.php')]);
        }
    }

    public function test_the_add_on_defines_its_index_from_config(): void
    {
        config(['statamic-converse.search_index_collections' => 'pages, blog', 'statamic-converse.search_index_drafts' => false]);

        $definition = ServiceProvider::searchIndexDefinition();

        $this->assertSame(['collection:pages', 'collection:blog'], $definition['searchables']);
        $this->assertSame(['title', 'content'], $definition['fields']);
        $this->assertArrayNotHasKey('filter', $definition);
    }

    public function test_env_file_quotes_values_with_spaces(): void
    {
        $env = $this->env();
        $env->set(['STATAMIC_CONVERSE_NAV_LABEL' => 'Site helper']);

        $this->assertStringContainsString('STATAMIC_CONVERSE_NAV_LABEL="Site helper"', File::get($this->dir.'/.env'));
        $this->assertSame('Site helper', $env->get('STATAMIC_CONVERSE_NAV_LABEL'));
    }

    public function test_env_file_reads_back_escaped_values(): void
    {
        $env = $this->env();
        $value = 'a "quoted" path\\to $HOME and spaces';
        $env->set(['STATAMIC_CONVERSE_NAV_LABEL' => $value]);

        $this->assertSame($value, $env->get('STATAMIC_CONVERSE_NAV_LABEL'));

        File::append($this->dir.'/.env', "SINGLE='it is \\n raw'\nBARE=plain\n");
        $this->assertSame('it is \\n raw', $env->get('SINGLE'));
        $this->assertSame('plain', $env->get('BARE'));
    }

    public function test_env_file_refuses_values_with_line_breaks(): void
    {
        $env = $this->env();
        $env->set(['KEEP' => 'yes']);

        foreach (["sk-abc\nINJECTED=1", "sk-abc\rINJECTED=1"] as $value) {
            try {
                $env->set(['ANTHROPIC_API_KEY' => $value]);
                $this->fail('A value with a line break was written.');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString("ANTHROPIC_API_KEY can't contain a line break", $e->getMessage());
            }
        }

        $this->assertNull($env->get('INJECTED'));
        $this->assertNull($env->get('ANTHROPIC_API_KEY'));
        $this->assertSame('yes', $env->get('KEEP'));
    }
}
