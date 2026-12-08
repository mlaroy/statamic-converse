<?php

namespace Cascadia\StatamicConverse;

use Cascadia\StatamicConverse\Console\MakeConverseTool;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Laravel\Ai\AiServiceProvider;
use Laravel\Converse\ConverseServiceProvider;
use ReflectionClass;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use Statamic\Providers\AddonServiceProvider;

class ServiceProvider extends AddonServiceProvider
{
    protected $vite = [
        'input' => [
            'resources/js/cp.js',
            'resources/css/cp.css',
        ],
    ];

    protected $commands = [
        MakeConverseTool::class,
    ];

    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__.'/../config/statamic-converse.php', 'statamic-converse');

        $this->app->bind(ActingUser::class);
        $this->app->singleton(ToolRegistry::class);

        // Before any provider boots, so Converse registers the CP connection's routes.
        $this->app->booting(fn () => $this->registerCpConnection());
    }

    public function bootAddon(): void
    {
        $this->registerPermission();
        $this->registerNav();
        $this->registerMigrations();
        $this->registerPublishables();
    }

    /**
     * The Converse web connection the CP chat uses. Its middleware is always
     * the add-on's, never statamic.cp.authenticated (see CanUseConverseAssistant).
     */
    protected function registerCpConnection(): void
    {
        $name = config('statamic-converse.connection');

        if (! $name) {
            return;
        }

        config(["converse.connections.{$name}" => [
            'driver' => 'web',
            'guard' => config('statamic.users.guards.cp'),
            'guests' => false,
            'transport' => 'stream',
            ...(array) config("converse.connections.{$name}", []),
            'middleware' => config('statamic-converse.middleware'),
        ]]);
    }

    protected function registerPermission(): void
    {
        Permission::extend(function () {
            Permission::group('converse', 'Converse', function () {
                Permission::register(Permissions::USE_ASSISTANT)
                    ->label('Use the Converse assistant')
                    ->description('Chat with the site\'s assistant in the control panel and in linked chat apps. Every change still needs approval and is limited to this user\'s own permissions.');
            });
        });
    }

    protected function registerNav(): void
    {
        Nav::extend(function ($nav) {
            $nav->tools(__(config('statamic-converse.nav_label', 'Assistant')))
                ->route('converse.assistant')
                ->icon(config('statamic-converse.nav_icon') ?: 'ai-chat-spark')
                ->can(Permissions::USE_ASSISTANT);
        });
    }

    /**
     * The Laravel AI SDK's and Converse's own migrations (their files are only
     * publishable), plus this add-on's string-id change. Laravel skips any
     * that were also published, because the file names match.
     */
    protected function registerMigrations(): void
    {
        if (! config('statamic-converse.migrations', true)) {
            return;
        }

        $this->loadMigrationsFrom([
            $this->packagePath(AiServiceProvider::class, '../database/migrations'),
            $this->packagePath(ConverseServiceProvider::class, '../database/migrations'),
            __DIR__.'/../database/migrations',
        ]);
    }

    protected function registerPublishables(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], 'statamic-converse-migrations');

        $this->publishes([
            __DIR__.'/../stubs/bot.php.stub' => base_path('routes/bot.php'),
            __DIR__.'/../stubs/SiteAssistant.php.stub' => app_path('Ai/Agents/SiteAssistant.php'),
        ], 'statamic-converse-example');
    }

    /**
     * @param  class-string  $provider
     */
    protected function packagePath(string $provider, string $path): string
    {
        return dirname((new ReflectionClass($provider))->getFileName()).'/'.$path;
    }
}
