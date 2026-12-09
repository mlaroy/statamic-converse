<?php

namespace Cascadia\StatamicConverse\Tests;

use Cascadia\StatamicConverse\ServiceProvider;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\AiServiceProvider;
use Laravel\Converse\ConverseServiceProvider;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;
use Laravel\Converse\User as ConverseUser;
use Statamic\Addons\Manifest;
use Statamic\Auth\PermissionCache;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Statamic\Testing\AddonTestCase;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;

abstract class TestCase extends AddonTestCase
{
    use PreventsSavingStacheItemsToDisk;
    use RefreshDatabase;

    protected string $addonServiceProvider = ServiceProvider::class;

    /**
     * The add-on edition this test class runs on (config/statamic/editions.php).
     * Null leaves it unset, like a site that never chose one.
     */
    protected ?string $edition = null;

    protected function getPackageProviders($app)
    {
        return [
            AiServiceProvider::class,
            ConverseServiceProvider::class,
            ...parent::getPackageProviders($app),
        ];
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('statamic.editions.pro', true);
        $app['config']->set('ai.providers.openai.key', 'test-key');
        $app['config']->set('converse.connections.slack', ['driver' => 'slack', 'bot_token' => 'test', 'webhook_secret' => 'test']);
        $app['config']->set('converse.connections.telegram', ['driver' => 'telegram', 'bot_token' => 'test', 'bot_username' => 'test_bot', 'webhook_secret' => 'test']);

        // AddonTestCase builds the manifest without the editions; a real install
        // reads them from composer.json.
        $json = json_decode($app['files']->get(__DIR__.'/../composer.json'), true);
        $app->make(Manifest::class)->manifest[$json['name']]['editions'] = $json['extra']['statamic']['editions'] ?? [];

        if ($this->edition !== null) {
            $app['config']->set('statamic.editions.addons.'.$json['name'], $this->edition);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();

        Collection::make('pages')->title('Pages')->routes('/{slug}')->save();
        Collection::make('articles')->title('Articles')->routes('/articles/{slug}')->save();
    }

    /**
     * A Statamic user that User::find() returns, with exactly these permissions.
     * Nothing is written to disk.
     *
     * @param  array<int, string>  $permissions
     */
    protected function staff(string $id, array $permissions = [], bool $super = false): StatamicUser
    {
        $user = User::make()->id($id)->email("{$id}@example.com")->set('name', $id);

        if ($super) {
            $user->makeSuper();
        }

        app(PermissionCache::class)->put($id, collect($permissions));
        User::partialMock()->shouldReceive('find')->with($id)->andReturn($user);

        return $user;
    }

    /**
     * Run the callback as a conversation turn by this chat user on this
     * connection. Chat app turns are direct messages unless told otherwise.
     */
    protected function inThread(string $connection, string $chatUserId, Closure $callback, bool $directMessage = true): mixed
    {
        // Build the thread the way the real driver does. The web driver puts no
        // user on the thread, only its owner ("<type>:<key>", or "session:..."
        // for a guest) as the channel id; see WebDriver::owner() and ::thread().
        $thread = $connection === 'cp'
            ? new Thread($connection, $chatUserId === '' ? 'session:guest' : 'Statamic\\Auth\\File\\User:'.$chatUserId, 'test-thread', directMessage: true)
            : new Thread($connection, 'test-channel', 'test-thread', new ConverseUser($chatUserId), directMessage: $directMessage);

        return app(ThreadContext::class)->for($thread, $callback);
    }

    protected function as(StatamicUser $user, Closure $callback, string $connection = 'cp'): mixed
    {
        return $this->inThread($connection, $user->id(), $callback);
    }

    protected function entry(string $collection, string $slug, bool $published = true, array $data = []): EntryContract
    {
        $entry = Entry::make()
            ->collection($collection)
            ->id("{$collection}-{$slug}")
            ->slug($slug)
            ->published($published)
            ->data(['title' => str($slug)->headline()->toString(), ...$data]);

        $entry->save();

        return $entry;
    }
}
