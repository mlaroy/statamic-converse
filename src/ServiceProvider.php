<?php

namespace Cascadia\StatamicConverse;

use Cascadia\StatamicConverse\ChangeLog\ChangeLog;
use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Cascadia\StatamicConverse\Console\Install;
use Cascadia\StatamicConverse\Console\MakeConverseTool;
use Cascadia\StatamicConverse\Http\Controllers\LinkAccountController;
use Cascadia\StatamicConverse\Http\Middleware\AuthenticateForLinking;
use Cascadia\StatamicConverse\Search\IncludeDrafts;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\Drivers\TeamsDriver;
use Cascadia\StatamicConverse\Support\Drivers\TelegramDriver;
use Cascadia\StatamicConverse\Support\FreshStatamic;
use Cascadia\StatamicConverse\Support\ProviderStatus;
use Cascadia\StatamicConverse\Support\SlackDriver;
use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Cascadia\StatamicConverse\Usage\UsageRecorder;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Converse\Accounts\PendingLink;
use Laravel\Converse\ConverseManager;
use Laravel\Converse\ConverseServiceProvider;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Http\Controllers\Accounts\LinkAccountController as ConverseLinkAccountController;
use ReflectionClass;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use Statamic\Facades\User;
use Statamic\Providers\AddonServiceProvider;
use Throwable;

class ServiceProvider extends AddonServiceProvider
{
    protected $vite = [
        'input' => [
            'resources/js/cp.js',
            'resources/css/cp.css',
        ],
    ];

    protected $commands = [
        Install::class,
        MakeConverseTool::class,
    ];

    public function register(): void
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__.'/../config/statamic-converse.php', 'statamic-converse');

        $this->app->bind(ActingUser::class);

        // Converse 1.1's Slack driver doesn't mark button clicks from a DM as
        // a DM and doesn't follow Slack's file redirects; this one does (see
        // Support\SlackDriver). All three chat apps' approval cards show tool
        // arguments as statamic-converse.card_arguments says.
        $this->callAfterResolving(ConverseManager::class, function (ConverseManager $converse): void {
            $converse->extend('slack', fn ($app, array $config) => new SlackDriver($config));
            // Approval cards show tool arguments as card_arguments says.
            $converse->extend('teams', fn ($app, array $config) => new TeamsDriver($config));
            $converse->extend('telegram', fn ($app, array $config) => new TelegramDriver($config));
        });

        // Converse's link page links the signed-in user as an Eloquent model;
        // this version links flat-file Statamic users too (StatamicAccount).
        $this->app->bind(ConverseLinkAccountController::class, LinkAccountController::class);
        $this->app->singleton(ToolRegistry::class);
        $this->app->singleton(ChangeRecorder::class);

        // Before any provider boots, so Converse registers the CP connection's routes.
        $this->app->booting(fn () => $this->registerCpConnection());
        $this->app->booting(fn () => $this->registerSearchIndex());
        $this->app->booting(fn () => $this->configureAccountLinking());
    }

    public function bootAddon(): void
    {
        $this->registerPermission();
        $this->recordProviderErrors();
        $this->recordChanges();
        Event::listen(JobProcessing::class, [FreshStatamic::class, 'handle']);
        $this->registerNav();
        $this->registerMigrations();
        $this->registerPublishables();
        $this->registerLinkAccountView();
    }

    /**
     * Converse's account link pages default to ['web', 'auth'] and redirect
     * to "/" afterwards. A Statamic site usually has no front-end login route,
     * so unless the site changed them, guests go to the CP login and come
     * back, and a linked account lands in the CP.
     */
    protected function configureAccountLinking(): void
    {
        if (config('converse.accounts.middleware', ['web', 'auth']) === ['web', 'auth']) {
            config(['converse.accounts.middleware' => ['web', AuthenticateForLinking::class]]);
        }

        if (config('converse.accounts.redirect', '/') === '/') {
            config(['converse.accounts.redirect' => '/'.trim(config('statamic.cp.route', 'cp'), '/')]);
        }
    }

    /**
     * Converse needs an app to register its "connect your account" page. A
     * site can replace this with Converse::linkAccountView() in its own provider.
     */
    protected function registerLinkAccountView(): void
    {
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'statamic-converse');

        Converse::linkAccountView(function (PendingLink $link, Request $request) {
            $chatUser = $link->user();
            $user = User::current();

            return view('statamic-converse::link-account', [
                'platform' => Str::headline(rescue(fn () => $link->platform(), $link->connection(), report: false)),
                'connection' => $link->connection(),
                'chatName' => $chatUser->name(),
                'chatUsername' => $chatUser->username(),
                'chatId' => $chatUser->id(),
                'fromDirectMessage' => $link->thread()->isDirectMessage(),
                'userName' => $user?->name() ?: $user?->email(),
                'userEmail' => $user?->email(),
                'action' => route('converse.accounts.link.store', ['token' => $link->token()]),
            ]);
        });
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

    /**
     * Defines the assistant's search index when create_search_index is on
     * and the site hasn't defined one with that name itself.
     */
    protected function registerSearchIndex(): void
    {
        $name = config('statamic-converse.search_index');

        if (! config('statamic-converse.create_search_index') || ! $name || config("statamic.search.indexes.{$name}")) {
            return;
        }

        config(["statamic.search.indexes.{$name}" => static::searchIndexDefinition()]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function searchIndexDefinition(): array
    {
        $list = fn (string $value) => array_values(array_filter(array_map('trim', explode(',', $value))));
        $collections = $list((string) config('statamic-converse.search_index_collections', '*'));

        return array_filter([
            'driver' => 'local',
            'searchables' => in_array('*', $collections, true) || $collections === []
                ? ['collection:*']
                : array_map(fn ($handle) => "collection:{$handle}", $collections),
            'fields' => $list((string) config('statamic-converse.search_index_fields', 'title,content')) ?: ['title'],
            'filter' => config('statamic-converse.search_index_drafts', true) ? IncludeDrafts::class : null,
        ]);
    }

    /**
     * Remember the latest AI provider failure (type only), so the chat can
     * explain a failed reply. Reporting carries on as normal.
     */
    protected function recordProviderErrors(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);

        if (method_exists($handler, 'reportable')) {
            $handler->reportable(function (Throwable $e) {
                ProviderStatus::record($e);
            });
        }
    }

    /**
     * Pro: the change record. The recorder checks ChangeLog::enabled() on
     * every event, so a free site records nothing.
     */
    protected function recordChanges(): void
    {
        Event::subscribe(ChangeRecorder::class);
        Event::listen(StepCompleted::class, [UsageRecorder::class, 'handle']);
    }

    protected function registerPermission(): void
    {
        Permission::extend(function () {
            Permission::group('converse', 'Converse', function () {
                Permission::register(Permissions::USE_ASSISTANT)
                    ->label('Use the Converse assistant')
                    ->description('Chat with the site\'s assistant in the control panel and in linked chat apps. Every change still needs approval and is limited to this user\'s own permissions.');

                if (ChangeLog::enabled()) {
                    Permission::register(Permissions::VIEW_CHANGES)
                        ->label('View everyone\'s changes in the Converse change log')
                        ->description('Everyone who can use the assistant sees their own changes in the change log. This lets someone see everyone\'s: who asked, who approved or rejected it, and what changed.');

                    Permission::register(Permissions::VIEW_USAGE)
                        ->label('View everyone\'s Converse usage')
                        ->description('See this month\'s tokens and estimated cost for each person and the whole site, with the spending caps.');
                }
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
            // Pro: the change record's table. Free sites don't get it.
            ...(ChangeLog::enabled() ? [__DIR__.'/../database/pro-migrations'] : []),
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
            __DIR__.'/../database/pro-migrations' => database_path('migrations'),
        ], 'statamic-converse-pro-migrations');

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
