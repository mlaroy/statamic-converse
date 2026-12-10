# Installation

How to install Converse for Statamic, choose an AI provider and register your bot. Back to the [README](../README.md).

## Requirements

- PHP 8.4
- Laravel 13.38 or later (Converse needs it; many Statamic 6 sites are still on Laravel 12)
- Statamic 6
- A database, but SQLite is enough. Your content and users stay flat-file; only the chat's own data (conversations, turns, pending approvals, linked chat accounts) goes in tables. A new Statamic site already has `DB_CONNECTION=sqlite` and an empty `database/database.sqlite`, so there's nothing to install. See [Flat-file sites](#flat-file-sites).
- A queue. The control panel chat works with `QUEUE_CONNECTION=sync`. Slack, Teams and Telegram need a real queue (`database` is fine) and a running worker, because those apps expect a reply within a few seconds.
- A cache store that supports locks, which Converse uses so one conversation handles one message at a time. The default `file` store works, as do `database` and `redis`. The `array` store doesn't.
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

To set things up by hand instead, run `php artisan migrate` and use the [settings](configuration.md#settings).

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

## Flat-file sites

This add-on works on a normal flat-file Statamic site.

- Entries, pages, collections and users stay in files. Nothing about how you edit content changes.
- The chat's own data lives in a database: conversations and messages, each turn's progress, approvals waiting for a click, and linked chat accounts. Converse and the Laravel AI SDK only store these in tables; there's no flat-file option.
- SQLite covers that: one file in `database/`, with no server to run. The installer's migration step creates the tables in it.
- Statamic users can stay flat-file. Converse can only link chat accounts to database models, so for each linked flat-file user the add-on keeps a small record with just their user id (table `statamic_converse_accounts`). If you move users to the database later, links keep working as long as the users keep the same ids.
- The SQLite file holds chat history, not content, so keep it out of Git. Laravel's default `database/.gitignore` already excludes `*.sqlite` files; leave that in place, especially if you use Statamic's Git automation.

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

`cp` is the connection the control panel chat uses. The add-on defines it for you (Converse's `web` driver) and always puts it behind `web`, `auth` and a check for the [permission](#permission) below. Don't put it behind Statamic's `statamic.cp.authenticated` middleware group: that group expects the CP's Inertia setup and breaks Converse's JSON and streaming requests.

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

To write tools of your own, see [Custom tools](custom-tools.md). To add Slack, Telegram or Teams, see [Chat apps](chat-apps.md).

## Permission

The add-on registers **"use converse assistant"**, in a "Converse" permission group. A person needs it (and "access cp") to see the chat page, reach the chat endpoints or use any of the tools from any channel. Super users always pass. Everything else comes from their existing permissions: the tools only read the collections they can view and change what they could change in the control panel.
