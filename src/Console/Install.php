<?php

namespace Cascadia\StatamicConverse\Console;

use Cascadia\StatamicConverse\ServiceProvider;
use Cascadia\StatamicConverse\Support\EnvFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Statamic\Console\RunsInPlease;
use Statamic\Facades\Collection;
use Statamic\Facades\Search;
use Symfony\Component\Console\Attribute\AsCommand;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\intro;
use function Laravel\Prompts\multiselect;
use function Laravel\Prompts\note;
use function Laravel\Prompts\outro;
use function Laravel\Prompts\password;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

/**
 * Walks through setup: the AI provider and its key, the example bot, the
 * control panel menu item, the search index, and the migrations.
 * Every choice is written to .env, so it can be changed later by hand.
 */
#[AsCommand(name: 'statamic-converse:install')]
class Install extends Command
{
    use RunsInPlease;

    protected $signature = 'statamic-converse:install';

    protected $description = 'Set up Converse for Statamic: AI provider, bot, menu item, search index and migrations';

    /** Chat providers in the Laravel AI SDK, and the .env variable each reads its key from. */
    public const PROVIDERS = [
        'openai' => ['OpenAI (the AI SDK default)', 'OPENAI_API_KEY'],
        'anthropic' => ['Anthropic (Claude)', 'ANTHROPIC_API_KEY'],
        'gemini' => ['Google Gemini', 'GEMINI_API_KEY'],
        'mistral' => ['Mistral', 'MISTRAL_API_KEY'],
        'xai' => ['xAI (Grok)', 'XAI_API_KEY'],
        'deepseek' => ['DeepSeek', 'DEEPSEEK_API_KEY'],
        'groq' => ['Groq', 'GROQ_API_KEY'],
        'openrouter' => ['OpenRouter', 'OPENROUTER_API_KEY'],
        'ollama' => ['Ollama (local models, no key)', null],
    ];

    protected EnvFile $env;

    /** @var array<int, string> */
    protected array $summary = [];

    public function handle(): int
    {
        $this->env = new EnvFile;

        intro('Converse for Statamic');

        $this->provider();
        $this->bot();
        $this->menuItem();
        $this->searchIndex();
        $this->migrations();
        $this->queue();

        note(implode("\n", $this->summary));

        outro('Done. Super users can use it now under Tools. To let other people use it, give their role the "Use the Converse assistant" permission (Users → Roles). If your config is cached, run php artisan config:clear.');

        return self::SUCCESS;
    }

    protected function provider(): void
    {
        $current = $this->env->get('STATAMIC_CONVERSE_PROVIDER') ?: 'openai';

        $provider = select(
            label: 'Which AI provider should the assistant use?',
            options: collect(self::PROVIDERS)->map(fn ($p) => $p[0])->all(),
            default: array_key_exists($current, self::PROVIDERS) ? $current : 'openai',
            hint: 'Others (Azure, Bedrock and more) work too: set STATAMIC_CONVERSE_PROVIDER by hand. See the README.',
        );

        // openai is the AI SDK's default, so it doesn't need setting.
        $this->env->set(['STATAMIC_CONVERSE_PROVIDER' => $provider === 'openai' ? null : $provider]);

        $keyVar = self::PROVIDERS[$provider][1];

        if (! $keyVar) {
            $this->summary[] = "Provider: {$provider} (uses OLLAMA_URL, default http://localhost:11434).";

            return;
        }

        if (filled($this->env->get($keyVar))) {
            $this->summary[] = "Provider: {$provider}, key found in {$keyVar}.";

            return;
        }

        if (confirm("{$keyVar} isn't set. Add the key to .env now?", default: true)) {
            $key = password("Paste your {$keyVar}", hint: 'It goes straight into .env and isn\'t shown.');

            if (filled($key)) {
                $this->env->set([$keyVar => trim($key)]);
                $this->summary[] = "Provider: {$provider}, key saved to {$keyVar}.";

                return;
            }
        }

        $this->summary[] = "Provider: {$provider}. Add {$keyVar} to .env before chatting.";
    }

    protected function bot(): void
    {
        $agent = app_path('Ai/Agents/SiteAssistant.php');
        $routes = base_path('routes/bot.php');

        if (! File::exists($routes) && ! File::exists($agent)) {
            if (confirm('Add the example bot (an "assistant" agent with the add-on\'s tools)?', default: true)) {
                $this->callSilently('vendor:publish', ['--tag' => 'statamic-converse-example']);
                $this->env->set(['STATAMIC_CONVERSE_BOT' => 'assistant']);
                $this->summary[] = 'Bot: example "assistant" added (routes/bot.php, app/Ai/Agents/SiteAssistant.php).';

                return;
            }
        }

        $bot = text(
            label: 'Which Converse bot should the control panel chat talk to?',
            default: $this->env->get('STATAMIC_CONVERSE_BOT') ?: 'assistant',
            required: true,
            hint: 'The name in Converse::agent(\'name\', ...) in routes/bot.php. Give it the "cp" connection.',
        );

        $this->env->set(['STATAMIC_CONVERSE_BOT' => $bot]);
        $this->summary[] = "Bot: {$bot}.";
    }

    protected function menuItem(): void
    {
        if (confirm('Use the default menu item (Tools → Assistant, with the AI chat icon)?', default: true)) {
            $this->env->set(['STATAMIC_CONVERSE_NAV_LABEL' => null, 'STATAMIC_CONVERSE_NAV_ICON' => null]);
            $this->summary[] = 'Menu: Tools → Assistant.';

            return;
        }

        $label = text('Menu label', default: $this->env->get('STATAMIC_CONVERSE_NAV_LABEL') ?: 'Assistant', required: true);
        $icon = text(
            label: 'Menu icon',
            default: $this->env->get('STATAMIC_CONVERSE_NAV_ICON') ?: 'ai-chat-spark',
            required: true,
            hint: 'Any icon name from Statamic\'s icon set, e.g. ai-chat-spark, chat-bubble, sparkles.',
        );

        $this->env->set([
            'STATAMIC_CONVERSE_NAV_LABEL' => $label === 'Assistant' ? null : $label,
            'STATAMIC_CONVERSE_NAV_ICON' => $icon === 'ai-chat-spark' ? null : $icon,
        ]);
        $this->summary[] = "Menu: Tools → {$label} ({$icon}).";
    }

    protected function searchIndex(): void
    {
        $existing = collect(config('statamic.search.indexes', []))->keys()
            ->reject(fn ($name) => $name === config('statamic-converse.search_index') && config('statamic-converse.create_search_index'))
            ->mapWithKeys(fn ($name) => [$name => "Use the \"{$name}\" index"]);

        $choice = select(
            label: 'How should the assistant search entries?',
            options: ['__create' => 'Create a new index for the assistant (recommended)']
                + $existing->all()
                + ['__none' => 'No index: match titles and slugs only'],
            default: '__create',
            hint: 'An index lets it find entries by what they say, not only by their titles.',
        );

        $clear = ['STATAMIC_CONVERSE_CREATE_INDEX' => null, 'STATAMIC_CONVERSE_INDEX_COLLECTIONS' => null, 'STATAMIC_CONVERSE_INDEX_FIELDS' => null, 'STATAMIC_CONVERSE_INDEX_DRAFTS' => null];

        if ($choice === '__none') {
            $this->env->set(['STATAMIC_CONVERSE_SEARCH_INDEX' => null] + $clear);
            $this->summary[] = 'Search: titles and slugs (no index).';

            return;
        }

        if ($choice !== '__create') {
            $this->env->set(['STATAMIC_CONVERSE_SEARCH_INDEX' => $choice] + $clear);
            $this->summary[] = "Search: the \"{$choice}\" index.";

            return;
        }

        $name = text('Index name', default: 'converse', required: true, validate: fn ($v) => preg_match('/^[a-z0-9_]+$/', $v) ? null : 'Use lowercase letters, numbers and underscores.');

        $handles = Collection::handles()->all();
        $collections = $handles === [] ? [] : multiselect(
            label: 'Which collections should it cover?',
            options: array_combine($handles, $handles),
            default: $handles,
            hint: 'Leave them all selected to cover every collection, including ones you add later.',
        );
        $all = $collections === [] || count($collections) === count($handles);

        $fields = text('Which fields hold the readable text?', default: 'title, content', required: true, hint: 'Field handles, separated by commas.');
        $drafts = confirm('Include drafts, so editors can find unpublished entries?', default: true);

        $this->env->set([
            'STATAMIC_CONVERSE_SEARCH_INDEX' => $name,
            'STATAMIC_CONVERSE_CREATE_INDEX' => 'true',
            'STATAMIC_CONVERSE_INDEX_COLLECTIONS' => $all ? '*' : implode(',', $collections),
            'STATAMIC_CONVERSE_INDEX_FIELDS' => implode(',', array_map('trim', explode(',', $fields))),
            'STATAMIC_CONVERSE_INDEX_DRAFTS' => $drafts ? 'true' : 'false',
        ]);

        // Define it in this process too, then build it.
        config([
            'statamic-converse.search_index_collections' => $all ? '*' : implode(',', $collections),
            'statamic-converse.search_index_fields' => $fields,
            'statamic-converse.search_index_drafts' => $drafts,
            "statamic.search.indexes.{$name}" => ServiceProvider::searchIndexDefinition(),
        ]);

        try {
            Search::index($name)->update();
            $this->summary[] = "Search: new \"{$name}\" index, built (".($all ? 'all collections' : implode(', ', $collections)).'; '.($drafts ? 'with' : 'without').' drafts). Statamic keeps it updated as entries are saved.';
        } catch (\Throwable $e) {
            warning("The index is set up but couldn't be built yet: {$e->getMessage()}");
            $this->summary[] = "Search: new \"{$name}\" index. Build it with: php please search:update {$name}";
        }
    }

    protected function migrations(): void
    {
        if (! confirm('Run the migrations now (conversation and approval tables)?', default: true)) {
            $this->summary[] = 'Migrations: not run. Run php artisan migrate before chatting.';

            return;
        }

        $this->call('migrate', ['--force' => true]);
        $this->summary[] = 'Migrations: done.';
    }

    protected function queue(): void
    {
        $this->summary[] = config('queue.default') === 'sync'
            ? 'Queue: sync. That works for the control panel chat. Slack, Teams and Telegram need a real queue and a running worker: set QUEUE_CONNECTION=database and run php artisan queue:work.'
            : 'Queue: '.config('queue.default').'. Keep a worker running (php artisan queue:work); the bot only replies while one is.';
    }
}
