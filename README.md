# Converse for Statamic

[Laravel Converse](https://github.com/laravel/converse) in Statamic. Your editors chat with your site's AI assistant in the control panel, and (with linked accounts) from Slack, Telegram and the other chat apps Converse supports.

The add-on gives you:

- a chat page in the control panel, under **Tools → Assistant**, built with Statamic's own UI components;
- a safety layer for tools that change content: a person approves every change, it runs as that person with their control panel permissions, and it's saved with them as `updated_by`;
- acting-user resolution on every channel: the signed-in user in the control panel and the terminal, the linked account in Slack or Telegram;
- a few basic tools: search entries, get an entry, publish and unpublish entries;
- `php please make:converse-tool` to scaffold your own write tools;
- a tool registry, so other packages can add tools to your bot.

It ships no agent of its own. Your site registers its bot and decides what it can do.

## Requirements

- PHP 8.4
- Laravel 13.38 or later (Converse needs it; many Statamic 6 sites are still on Laravel 12)
- Statamic 6
- A database. Converse stores threads, runs and approvals in tables.
- A queue worker. Converse answers each message on the queue. `QUEUE_CONNECTION=sync` works for local testing.
- An AI provider key for the [Laravel AI SDK](https://github.com/laravel/ai), such as `ANTHROPIC_API_KEY` or `OPENAI_API_KEY`.
  The example agent uses the AI SDK's default provider, OpenAI. To use another, set `STATAMIC_CONVERSE_PROVIDER=anthropic` (or `gemini`, ...) along with that provider's key.

## Install

```bash
composer require mlaroy/statamic-converse
php artisan migrate
```

The migrations create the Laravel AI SDK and Converse tables, and change their user id columns to strings, because Statamic user ids are UUIDs. If you'd rather publish and manage the migrations yourself, set `'migrations' => false` in the config and publish them with `php artisan vendor:publish --tag=statamic-converse-migrations` (plus the AI SDK's and Converse's own tags).

You don't need `php artisan converse:install`: it scaffolds an Inertia page for a regular Laravel app, which the control panel doesn't use. Publish Converse's config only if you're setting up Slack, Telegram or Teams: `php artisan vendor:publish --tag=converse-config`.

Publish this add-on's config if you want to change it:

```bash
php artisan vendor:publish --tag=statamic-converse-config
```

## Settings

All optional, in `.env` (or publish `config/statamic-converse.php`):

| Variable | What it does | Default |
|---|---|---|
| `STATAMIC_CONVERSE_BOT` | The Converse bot the control panel chat talks to | none |
| `STATAMIC_CONVERSE_PROVIDER` | The AI provider for the example agent, e.g. `anthropic` | the AI SDK's default, `openai` |
| `STATAMIC_CONVERSE_NAV_LABEL` | The label of the item under Tools | `Assistant` |
| `STATAMIC_CONVERSE_NAV_ICON` | Its icon, any name from Statamic's icon set | `ai-chat-spark` |
| `STATAMIC_CONVERSE_SEARCH_INDEX` | A Statamic search index `search_entries` uses for text searches, so it can match content as well as titles. Results stay limited to collections the person can view. | none (titles and slugs) |

A dedicated index works best: your collections, with the fields that hold readable text. Statamic's indexes skip drafts unless you give them a filter; to let editors find drafts too, use the add-on's filter:

```php
'converse' => [
    'driver' => 'local',
    'searchables' => ['collection:*'],
    'fields' => ['title', 'content'],
    'filter' => \Cascadia\StatamicConverse\Search\IncludeDrafts::class,
],
```

Then run `php please search:update converse` once. Statamic keeps it up to date as entries are saved.

## Registering a bot

Publish the example agent and bot file to start from:

```bash
php artisan vendor:publish --tag=statamic-converse-example
```

That gives you `app/Ai/Agents/SiteAssistant.php` and `routes/bot.php`:

```php
use App\Ai\Agents\SiteAssistant;
use Laravel\Converse\Facades\Converse;

Converse::agent('assistant', SiteAssistant::class)
    ->connections(['cp', 'terminal']);
```

Then point the control panel at it in `.env`:

```
STATAMIC_CONVERSE_BOT=assistant
```

`cp` is the connection the control panel chat uses. The add-on defines it for you (Converse's `web` driver) and always puts it behind `web`, `auth` and a check for the permission below. Don't put it behind Statamic's `statamic.cp.authenticated` middleware group: that group expects the CP's Inertia setup and breaks Converse's JSON and streaming requests.

The agent's tools come from the registry, plus any of your own:

```php
public function tools(): iterable
{
    return [
        ...app(ToolRegistry::class)->tools(),
        new \App\Ai\Tools\UpdateEntryTitle,
    ];
}
```

Try it from the terminal as one of your Statamic users. Approvals work there too: answer "yes" or "no".

```bash
php artisan converse:chat assistant --user=<statamic user id>
```

## Writing a safe tool

```bash
php please make:converse-tool UpdateEntryTitle
```

This creates `app/Ai/Tools/UpdateEntryTitle.php`, extending `Cascadia\StatamicConverse\Tools\WriteTool`. A write tool:

- **always needs approval.** `shouldRequestApproval()` is final and ignores `withoutApproval()`. You write `approvalReason()`, which is shown on the approval card; say exactly what will change, e.g. `Price: $500,000 → $525,000`.
- **runs as the person asking.** `actingUser()` returns their Statamic user, or throws `CannotActException` with a reason the bot can pass on.
- **checks the control panel's own permissions.** `refusal($user, $entry, ['edit', 'publish'])` runs Statamic's entry policies and returns why not, or null.
- **saves as that person.** `saveAs($entry, $user)` sets `updated_by`.
- **respects revisions.** On collections with revisions, `refusal()` refuses by default. Set `'revisions' => 'working_copy'` in the config and `saveAs()` saves the change as a working copy for review instead. Publishing and unpublishing are always refused on those collections.

If your tool can't extend `WriteTool`, use the `WritesAsStatamicUser` trait (implement `Approvable` and `Tool` yourself). Read-only tools can use `ActsAsStatamicUser` for `actingUser()`, `viewableCollections()` and `findEntry()`, which only see collections the person can view (`view {collection} entries`).

## The basic tools

| Tool | What it does |
|---|---|
| `search_entries` | Finds entries by title or slug, in collections the person can view |
| `get_entry` | One entry's status, links, last change and field values |
| `publish_entries` | Publishes entries, one approval for the batch, all or nothing |
| `unpublish_entries` | Takes entries off the site; nothing is deleted |

There are no delete tools. Remove any of these from `tools` in the config if your bot shouldn't have them.

## Tool packs

Other packages can add tools to the registry from their service providers, and every bot that uses the registry picks them up:

```php
use Cascadia\StatamicConverse\Tools\ToolRegistry;

public function boot(): void
{
    $this->app->make(ToolRegistry::class)->register([
        SomePackTool::class,
        AnotherPackTool::class,
    ]);
}
```

Tool packs should build their write tools on `WriteTool` (or the `WritesAsStatamicUser` trait), so they get the same approvals and permission checks.

## Slack, Telegram and linked accounts

Set up the platform with Converse first (`php artisan converse:setup slack`), add its connection to your bot, and you're chatting.

A Slack or Telegram user isn't a Statamic user, so the add-on resolves them through Converse's [linked accounts](https://github.com/laravel/converse): the chat user links their account once, and `AccountLinker::account()` returns the application user they linked to. The add-on turns that into a Statamic user and checks their permissions like anywhere else. Unlinked chat users are refused, and the bot says why. Use Converse's `RequireLinkedAccount` middleware if you want to ask them to link before anything else.

**Linked accounts need database users.** Converse links chat accounts to Eloquent models, so they work with Statamic's [database (Eloquent) users](https://statamic.dev/tips/storing-users-in-a-database). With the default flat-file users, nobody can link, so tools refuse everything outside the control panel and the terminal. The control panel chat works either way. If your linked model isn't Statamic's own user model, give it a `toStatamicUser()` method.

## Permission

The add-on registers **"use converse assistant"**, in a "Converse" permission group. A person needs it (and "access cp") to see the chat page, reach the chat endpoints or use any of the tools from any channel. Super users always pass. Everything else comes from their existing permissions: the tools only read the collections they can view and change what they could change in the control panel.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

MIT. The chat components started from Converse's Vue starter (MIT).
