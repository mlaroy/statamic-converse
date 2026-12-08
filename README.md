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
  The example agent uses the AI SDK's default provider, OpenAI. To use another, see [Choosing an AI provider](#choosing-an-ai-provider).

## Install

```bash
composer require mlaroy/statamic-converse
php please statamic-converse:install
```

The installer walks you through setup and writes each choice to `.env`, so you can change any of them later by hand:

1. **AI provider:** pick one, and paste its API key if it isn't in `.env` yet (the input is hidden).
2. **Bot:** add the example "assistant" bot, or name your own.
3. **Menu item:** keep the default (Tools → Assistant) or choose your own label and icon.
4. **Search:** create a new index for the assistant (choose its collections, fields, and whether to include drafts; it's built straight away), use an existing index, or skip the index and match titles only.
5. **Migrations:** run them now or later.

To set things up by hand instead, run `php artisan migrate` and use the settings below.

The migrations create the Laravel AI SDK and Converse tables, and change their user id columns to strings, because Statamic user ids are UUIDs. If you'd rather publish and manage the migrations yourself, set `'migrations' => false` in the config and publish them with `php artisan vendor:publish --tag=statamic-converse-migrations` (plus the AI SDK's and Converse's own tags).

You don't need `php artisan converse:install`: it scaffolds an Inertia page for a regular Laravel app, which the control panel doesn't use. Publish Converse's config only if you're setting up Slack, Telegram or Teams: `php artisan vendor:publish --tag=converse-config`.

Publish this add-on's config if you want to change it:

```bash
php artisan vendor:publish --tag=statamic-converse-config
```

## Choosing an AI provider

The add-on doesn't store or look up API keys itself. The Laravel AI SDK does, from its own config file, `config/ai.php`. Each provider there has a name (`anthropic`, `openai`, `gemini` and so on) and reads its key from one `.env` variable.

To choose a provider, set two things in `.env`:

1. **The provider's name** in `STATAMIC_CONVERSE_PROVIDER`. It must match a provider name in `config/ai.php`.
2. **That provider's key**, in the variable the AI SDK reads for it.

For example, to use Anthropic:

```env
STATAMIC_CONVERSE_PROVIDER=anthropic
ANTHROPIC_API_KEY=your-key
```

With `STATAMIC_CONVERSE_PROVIDER` empty, the example agent uses the AI SDK's `default` provider, `openai`, which reads `OPENAI_API_KEY`.

| `STATAMIC_CONVERSE_PROVIDER` | Key variable |
|---|---|
| `openai` (the default) | `OPENAI_API_KEY` |
| `anthropic` | `ANTHROPIC_API_KEY` |
| `gemini` | `GEMINI_API_KEY` |
| `mistral` | `MISTRAL_API_KEY` |
| `xai` | `XAI_API_KEY` |
| `deepseek` | `DEEPSEEK_API_KEY` |
| `groq` | `GROQ_API_KEY` |
| `openrouter` | `OPENROUTER_API_KEY` |
| `ollama` (local models) | `OLLAMA_URL` (defaults to `http://localhost:11434`); no key needed |

Some providers need more than a key: `azure` needs `AZURE_OPENAI_URL` and a deployment name, and `bedrock` needs AWS credentials and a region. Their variables are listed in the AI SDK's `config/ai.php`. To see or change any of this (other providers, custom URLs, the default provider), publish that file:

```bash
php artisan vendor:publish --tag=ai-config
```

If you write your own agent instead of the example one, it chooses its provider the same way any AI SDK agent does: `provider()` returns a provider name, and the key comes from `config/ai.php`. To follow the add-on's setting, return `\Cascadia\StatamicConverse\Support\AiProvider::resolve()`.

## Settings

All optional, in `.env` (or publish `config/statamic-converse.php`):

| Variable | What it does | Default |
|---|---|---|
| `STATAMIC_CONVERSE_BOT` | The Converse bot the control panel chat talks to | none |
| `STATAMIC_CONVERSE_PROVIDER` | The AI provider for the example agent, e.g. `anthropic`. Set its key too: see [Choosing an AI provider](#choosing-an-ai-provider) | the AI SDK's default, `openai` |
| `STATAMIC_CONVERSE_NAV_LABEL` | The label of the item under Tools | `Assistant` |
| `STATAMIC_CONVERSE_NAV_ICON` | Its icon, any name from Statamic's icon set | `ai-chat-spark` |
| `STATAMIC_CONVERSE_CREATE_INDEX` | Let the add-on define the search index itself (the installer turns this on). Ignored if your search config already has an index with that name | `false` |
| `STATAMIC_CONVERSE_INDEX_COLLECTIONS` / `_FIELDS` / `_DRAFTS` | That index's collections (`*` for all), fields and whether it includes drafts | `*` / `title,content` / `true` |
| `STATAMIC_CONVERSE_CHANNELS` | Let the tools run in Slack or Telegram channels and groups, not only in direct messages. In a channel, several people's messages can end up in one turn, so leave this off unless you trust everyone there. The control panel and terminal aren't affected | `false` |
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
- **only runs when a person asked.** Write tools aren't offered on turns started by a schedule or `$thread->prompt()`, or in chat app channels (see `STATAMIC_CONVERSE_CHANNELS`). `WriteTool::shouldRegister()` decides; Converse and the registry both check it.
- **respects revisions.** On collections with revisions, `refusal()` refuses by default. Set `'revisions' => 'working_copy'` in the config and `saveAs()` saves the change as a working copy for review instead. Publishing and unpublishing are always refused on those collections.

If your tool can't extend `WriteTool`, use the `WritesAsStatamicUser` trait (implement `Approvable` and `Tool` yourself). Read-only tools can use `ActsAsStatamicUser` for `actingUser()`, `viewableCollections()` and `findEntry()`, which only see entries the person can view. `findEntry()` returns null when a slug or title matches more than one entry; `missingEntry()` says why, so the bot can ask again by id.

## The basic tools

| Tool | What it does |
|---|---|
| `search_entries` | Finds entries by title or slug, in collections the person can view |
| `get_entry` | One entry's status, links, last change and field values (not fields hidden in the blueprint) |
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

A Slack or Telegram user isn't a Statamic user, so the add-on resolves them through Converse's [linked accounts](https://github.com/laravel/converse). Each person connects their chat account once; after that, the bot acts as their Statamic user, with their permissions, like anywhere else. Unconnected chat users are refused, and the bot says why. The tools only work in direct messages with the bot unless you turn on `STATAMIC_CONVERSE_CHANNELS`.

To ask people to connect before anything else, add Converse's `RequireLinkedAccount` middleware to your bot. It skips the control panel chat and the terminal, where the user is already known:

```php
use Laravel\Converse\Accounts\RequireLinkedAccount;

Converse::agent('assistant', SiteAssistant::class)
    ->connections(['cp', 'slack'])
    ->middleware(RequireLinkedAccount::class);
```

An unconnected Slack user then gets a **Connect account** button. It opens a page on your site. If they aren't signed in, it sends them to the control panel login first and back afterwards. The page shows the chat account's platform, username and account id, and warns people not to continue with a link someone else sent them. They confirm, and they're connected.

### Linked accounts page

Each person can see the chat accounts linked to their own Statamic user, and unlink any of them, on the **Linked accounts** page. To get there, open **Tools → Assistant** and click **Linked accounts** at the top of the chat, or go straight to `/cp/converse/accounts`.

The page lists each linked account's platform, display name, username, account id and when it was connected. Unlinking takes effect immediately: the next message from that chat account gets the **Connect account** button again. People only ever see their own links, and the page needs the same "Use the Converse assistant" permission as the chat. When a user is deleted, their links are removed automatically.

This works with Statamic's default flat-file users and with [database users](https://statamic.dev/tips/storing-users-in-a-database). Converse can only link to an Eloquent model, so for a flat-file user the add-on links a small `StatamicAccount` record holding their user id (table `statamic_converse_accounts`). Database users link their real model. If you link some other model, give it a `toStatamicUser()` method.

The add-on registers the connect page for you. To use your own, call `Converse::linkAccountView()` in your app's service provider.

## Permission

The add-on registers **"use converse assistant"**, in a "Converse" permission group. A person needs it (and "access cp") to see the chat page, reach the chat endpoints or use any of the tools from any channel. Super users always pass. Everything else comes from their existing permissions: the tools only read the collections they can view and change what they could change in the control panel.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

MIT. The chat components started from Converse's Vue starter (MIT).
