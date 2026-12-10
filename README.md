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

## Status

This is an early release (0.x). It works, it's tested (84 tests), and it's been used end to end in the control panel and in Slack, but expect changes as Laravel Converse itself matures (it's at 1.1). Until 1.0, minor versions may include breaking changes; the [changelog](CHANGELOG.md) will say so.

Current limits:

- The basic tools cover finding, reading, publishing and unpublishing entries. Editing fields and Bard content is up to the tools you write (or a future tools pack).
- Telegram and Teams use the same linked-account code as Slack, but only Slack has been tested live so far.
- Every reply calls your AI provider, which bills you for it. See [Good to know](#good-to-know).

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

## Flat-file sites

This add-on works on a normal flat-file Statamic site.

- Entries, pages, collections and users stay in files. Nothing about how you edit content changes.
- The chat's own data lives in a database: conversations and messages, each turn's progress, approvals waiting for a click, and linked chat accounts. Converse and the Laravel AI SDK only store these in tables; there's no flat-file option.
- SQLite covers that: one file in `database/`, with no server to run. The installer's migration step creates the tables in it.
- Statamic users can stay flat-file. Converse can only link chat accounts to database models, so for each linked flat-file user the add-on keeps a small record with just their user id (table `statamic_converse_accounts`). If you move users to the database later, links keep working as long as the users keep the same ids.
- The SQLite file holds chat history, not content, so keep it out of Git. Laravel's default `database/.gitignore` already excludes `*.sqlite` files; leave that in place, especially if you use Statamic's Git automation.

## Good to know

Things that aren't obvious until they bite:

- **Restart the queue worker after changing `.env`.** A running worker keeps the settings it started with. A common symptom: Slack replies fail with `not_authed` because the worker started before the Slack token was added.
- **Blueprint changes reach the bot on its next message.** Statamic keeps blueprints in a per-request cache that a queue worker would otherwise hold on to, so the add-on starts each Converse job with a fresh one. You don't need to restart the worker after editing a blueprint. The model may still remember fields from earlier in a long chat, so a new chat is the surest way to see a big change.
- **Cached config.** If you run `php artisan config:cache` (most deploys do), `.env` changes only apply after `php artisan config:clear` or another `config:cache`.
- **Each message costs money.** Every reply calls your AI provider on your account. Converse limits each person to 10 messages a minute in the control panel chat by default. Pro adds usage reports and monthly spending caps (see the Pro edition below).
- **Prompt caching keeps replies cheaper.** Most of what each reply sends is the same every time: the instructions and the tool definitions. The example agent marks both for caching with the AI SDK's `#[CacheInstructions]` and `#[CacheToolDefinitions]` attributes, which Anthropic uses (cached input costs about a tenth). OpenAI, xAI and Gemini cache repeated prefixes on their own, so the main thing is to keep your agent's instructions the same from reply to reply (no dates or names in them).
- **What goes to the AI provider.** The messages people type, plus what the tools return: entry titles, statuses, URLs and field values. Fields hidden in the blueprint, and users' emails and passwords, are never sent. Check your provider's data terms before pointing it at private content.
- **Approvals expire after an hour,** and only the person who asked can click Approve or Reject. After an hour, ask again. Change it with Converse's `turns.approval_ttl` setting.
- **Direct messages only, by default.** In Slack or Teams channels, several people's messages can merge into one request, so the tools only work in DMs with the bot. Set `STATAMIC_CONVERSE_CHANNELS=true` to allow channels.
- **Scheduled posts can't change content.** If your bot posts on a schedule, it can read but never offer write tools, because no one is asking.
- **Collections with revisions:** publishing and unpublishing there are always refused, so those changes still go through review in the control panel. For your own write tools that edit fields, the `revisions` config option can save a working copy for review instead of refusing. Creating new drafts there is fine whatever that option says (Pro's `create_entry` and CSV imports), since a draft isn't live; publishing as part of a create or import is refused like any other publish.
- **What you approve is what runs.** When a card is shown, the add-on remembers exactly what it would do. If the content changes before someone clicks Approve (another editor saves the entry, a file with the same name turns up), nothing runs and the assistant says "This changed since you approved it", so it can ask again. This uses your cache store, so it needs one that's shared between the web server and the queue worker (`file`, `database` or `redis`). A request that would be refused completely gets no card at all; the assistant hears why and tells the person. The add-on's own tools always work this way. Your own tools do when they implement `plan()`, as the ones `make:converse-tool` generates do (see [Writing a safe tool](#writing-a-safe-tool)).
- **The search index builds once, then keeps itself up to date** whenever entries are saved. If you change which fields it covers, rebuild it: `php please search:update <index>`.
- **Chat apps need a public HTTPS address.** Slack and the others send messages to your site, so `*.test` sites can't receive them. Locally, share the site with `herd share`, Expose or ngrok. Free share addresses usually change each time they start, so the chat app's settings need updating when that happens.
- **Two names for the same person.** In Slack, the bot acts as whoever linked that Slack account. A shared Slack login means a shared Statamic user, so link personal accounts only.
- **Converse's chat app drivers, with three small fixes.** Slack, Teams and Telegram still run on Converse's own drivers. The add-on registers thin subclasses of them (with `ConverseManager::extend()`) that change three things: in Slack, a button click in a direct message counts as a direct message (Converse 1.1 doesn't mark it, so Approve and Reject would fail) and files Slack serves through a redirect download; in all three, approval cards show tool arguments as `STATAMIC_CONVERSE_CARD_ARGUMENTS` says. If your app also extends one of these drivers, only the last one registered is used, so extend the add-on's class (`Cascadia\StatamicConverse\Support\SlackDriver`, `Support\Drivers\TeamsDriver` or `Support\Drivers\TelegramDriver`) to keep both.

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
| `STATAMIC_CONVERSE_CAP_USER_TOKENS` / `_CAP_USER_COST` | Pro: each person's monthly limit in tokens or estimated US dollars. Empty means no limit | none |
| `STATAMIC_CONVERSE_CAP_SITE_TOKENS` / `_CAP_SITE_COST` | Pro: the whole site's monthly limit | none |
| `STATAMIC_CONVERSE_MARKDOWN_HTML` | Pro: let the assistant save raw HTML in Markdown fields. Off by default, so HTML is stripped and unsafe links dropped, the same as Bard. Turn it on only if everyone who approves changes will check the HTML | `false` |
| `STATAMIC_CONVERSE_CARD_ARGUMENTS` | What approval cards show under the reason for the add-on's own tools, in Slack, Teams, Telegram and the control panel's Details: `none` (nothing; the reason already lists every change), `readable` (a short version, entries by title) or `raw` (the arguments as sent, with ids). A site's own tools always show theirs | `none` |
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

This creates `app/Ai/Tools/UpdateEntryTitle.php`, extending `Cascadia\StatamicConverse\Tools\WriteTool`. As generated, it's a small working example that changes one field (the title) on one entry, so you can try it straight away and then make it your own. Add it to your agent's `tools()` (see [Registering a bot](#registering-a-bot)). A write tool:

- **always needs approval.** `shouldRequestApproval()` is final and ignores `withoutApproval()`. You write `approvalReason()`, which is shown on the approval card; say exactly what will change, e.g. `Price: $500,000 → $525,000`.
- **runs as the person asking.** `actingUser()` returns their Statamic user, or throws `CannotActException` with a reason the bot can pass on.
- **checks the control panel's own permissions.** `refusal($user, $entry, ['edit', 'publish'])` runs Statamic's entry policies and returns why not, or null.
- **saves as that person.** `saveAs($entry, $user)` sets `updated_by`. On the Pro edition, it's also how the change lands in the change log with its before and after values. Look entries up with `findEntry()` so the "before" values are the ones the tool started from.
- **only runs when a person asked.** Write tools aren't offered on turns started by a schedule or `$thread->prompt()`, or in chat app channels (see `STATAMIC_CONVERSE_CHANNELS`). `WriteTool::shouldRegister()` decides; Converse and the registry both check it.
- **respects revisions.** On collections with revisions, `refusal()` refuses by default. Set `'revisions' => 'working_copy'` in the config and `saveAs()` saves the change as a working copy for review instead. Publishing and unpublishing are always refused on those collections.

### What you approve is what runs

The generated tool also implements `plan()`, and it's worth keeping. `plan($user, $request)` works out what the change would do (which entry, and the old and new values) or returns a string saying why it can't run. The add-on calls it when the card is shown and remembers the answer. Then `handle()` works the plan out again and starts with:

```php
if ($problem = $this->approvedPlanProblem($request, $plan)) {
    return $this->error($problem);
}
```

What the person gets from that:

- **No surprises.** If the entry changed between the card and the click (another editor saved it, say), nothing runs and the assistant hears "This changed since you approved it", so it can ask again.
- **No pointless cards.** When the plan is a refusal (no permission, entry not found, nothing to change), there's no card at all. The assistant hears the reason and passes it on.
- **A clear card.** `approvalReason()` can describe the plan (`planForApproval($request)` returns it), so the card names the entry and shows old → new.

Put entries, strings and numbers in the plan. The add-on compares plans by entry id and value, so other fields on the same entry can change meanwhile without stopping it. A tool without `plan()` still needs approval and still runs as the person, but it gets none of the above.

If your tool can't extend `WriteTool`, use the `WritesAsStatamicUser` trait (implement `Approvable` and `Tool` yourself). You'll get approvals and permission checks, but not the plan checks above.

### Read-only tools

```bash
php please make:converse-tool LatestEntries --read
```

This creates a tool that needs no approval, using the `ActsAsStatamicUser` trait. As generated, it lists the newest entries the person can view. The trait gives you `actingUser()`, `viewableCollections()` and `findEntry()`, which only see entries the person could view in the control panel. `findEntry()` returns null when a slug or title matches more than one entry; `missingEntry()` says why, so the bot can ask again by id.

## The basic tools

| Tool | What it does |
|---|---|
| `search_entries` | Finds entries by title or slug, in collections the person can view |
| `get_entry` | One entry's status, links, last change and field values (not fields hidden in the blueprint) |
| `publish_entries` | Publishes entries, one approval for the batch, all or nothing (up to 20 at a time, 100 on Pro) |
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

Set up the platform with Converse, add its connection to your bot, and connect each person's account once.

### Connecting a Slack app, step by step

1. **Use a real queue.** In `.env`, set `QUEUE_CONNECTION=database`, then start a worker in its own terminal with `php artisan queue:work`. Keep it running; the bot only replies while it is.
2. **Give your site a public HTTPS address.** On a live site, that's its normal URL. Locally, run `herd share` (or Expose or ngrok) and copy the `https://` address it prints. Keep it running too.
3. **Get a Slack configuration token.** At [api.slack.com/apps](https://api.slack.com/apps), under **Your App Configuration Tokens**, click **Generate Token** for your workspace and copy the access token (it starts with `xoxe.`). It expires after 12 hours, and Converse doesn't save it.
4. **Run Converse's setup:** `php artisan converse:setup slack --bot=assistant` (use your bot's name).
   - Paste the configuration token and agree to create the app. Don't also click "Create an App" on Slack's site; the command has already done it.
   - When it shows the install link, open it and install the app to your workspace. Then, on the app's **OAuth & Permissions** page, copy the **Bot User OAuth Token** (`xoxb-…`) and paste it into the terminal.
   - When it asks for the public URL, paste the address from step 2.
   - It writes `SLACK_BOT_TOKEN` and `SLACK_WEBHOOK_SECRET` to `.env`, and points Slack's events and button clicks at `<your-url>/converse/assistant/slack`.
5. **Add Slack to your bot** in `routes/bot.php`, with the middleware that asks people to connect first:

   ```php
   Converse::agent('assistant', SiteAssistant::class)
       ->connections(['cp', 'terminal', 'slack'])
       ->middleware(RequireLinkedAccount::class);
   ```

6. **Restart the queue worker** (Ctrl+C, then `php artisan queue:work` again), so it picks up the new Slack settings.
7. **Connect your account.** Sign in to the control panel in your browser. In Slack, send the bot a direct message. It replies with a **Connect account** button. Click it, check the details on the page, and click **Connect**. From then on, the bot acts as you.
8. **Try it.** Ask "What pages are on the site?", then something that changes content, such as "Unpublish the About page". You'll get **Approve** and **Reject** buttons; nothing changes until you click Approve.

If your local share address changes (free tunnels do), run `php artisan converse:setup slack --bot=assistant` again and keep the existing app; it updates the addresses.

Telegram and Teams follow the same pattern with `converse:setup telegram` or `converse:setup teams`. See the [Converse docs](https://github.com/laravel/converse) for their details.

### How accounts are matched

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

## Pro edition

Converse for Statamic has a free edition and a Pro edition. Everything above is in both. Pro adds:

- **Content tools.** The assistant can create and edit content, always through an approval card and only as far as the person's own control panel permissions go:

  | Tool | What it does |
  |---|---|
  | `describe_collection` | Lists a collection's fields (handle, type, required, options), its taxonomies and sites, so the model fills things in properly |
  | `list_terms` | Lists a taxonomy's terms, or the taxonomies |
  | `search_assets` | Finds existing assets by filename, folder or alt text, in containers the person can view |
  | `create_entry` | Creates one entry as a draft. Values are checked against the blueprint like the create form, the slug is made from the title the way Statamic does it, and structured collections get it at the top level. Publishing is a separate approval |
  | `update_entry_fields` | Changes fields on one entry: text, textarea, markdown, integer, float, toggle, date, select, radio, button group, checkboxes, slug, title, Bard and assets. The card shows each field's old and new value. Replicator, grid, entries and other fieldtypes are refused for now |
  | `create_term` | Adds a term to a taxonomy |
  | `rename_term` | Renames a term; the slug only changes when the person asks |
  | `list_asset_folders` | Lists the folders in the asset containers, so the assistant can ask where an upload goes |
  | `list_chat_files` | Lists the files attached in this chat (control panel or chat app), with the ids `upload_attachment` takes |
  | `list_globals` | Lists the global sets (site-wide settings) the person can edit |
  | `get_globals` | One global set's values on one site, with every field (empty ones too) and which values are inherited from another site |
  | `update_asset_fields` | Changes an existing asset's own fields (alt text, title, caption, whatever its container's blueprint has); needs "edit {container} assets" |
  | `inspect_csv` | Reads a CSV attached in the chat on the server: its columns, row count, column types and a few sample rows |
  | `inspect_pdf` | Reads a PDF attached in the chat on the server: page count, each page's text and the images in it |
  | `preview_csv_import` | Shows what an import would do with a column-to-field mapping: new, updated, unchanged and skipped rows, with reasons, changing nothing |
  | `import_csv` | Creates and updates entries from the CSV in one approval |
  | `update_global_fields` | Changes fields on one site's global set, with the same field types and checks as `update_entry_fields` |
  | `upload_attachment` | Saves an image or PDF the person attached in the chat as an asset, and can put it on an entry's Assets field in the same approval |
  | `tag_entries` | Adds or removes terms on up to 100 entries in one approval, all or nothing, using each entry's terms field and refusing collections that don't use that taxonomy |

  **Text that could carry code.** Markdown fields get the same treatment as Bard: raw HTML is stripped and links with unsafe addresses (like `javascript:`) lose them, unless you set `STATAMIC_CONVERSE_MARKDOWN_HTML=true`. Text and textarea values are saved as written, since templates normally escape them, but the card says when one contains HTML, a script, event attributes or links, and lists the links. New values show in full on the card up to 800 characters, then "+N more characters". CSV cards name every row that contains HTML or links, even past the rows they list.

  Values the blueprint rejects (a missing required field, a word where a number goes, an option that doesn't exist) come back as a plain refusal, and nothing changes.

  **Bard.** The model writes Markdown, which goes through Statamic's Markdown parser (raw HTML is stripped and unsafe links dropped) and then Statamic's own conversion to Bard's format. It can only use the formatting the field's toolbar offers; anything else, like a heading level or a table the field doesn't have, is refused by name. If a field already has sets, it won't replace the whole field, so nothing is lost; it can add text at the start or end instead. Sets themselves are changed one operation at a time with the `sets` option of `update_entry_fields` and `update_global_fields`: change a set's own values, add a set of an allowed type at a position ("after paragraph 2", "start", "before" another set), remove one, or move one. A set's fields follow the same fieldtypes and checks as any other field, and nothing else in the field changes. The card says exactly what happens, e.g. "Callout set (id abc123): Text: old → new" or "Add Callout set after paragraph 2". Fields that save HTML get HTML. The approval card shows the start of the old and new text and lists every link in the new text, and the change log keeps it as readable text. Links and images only keep safe addresses (web, email, phone, `statamic://`, relative links and anchors). `get_entry` shows Bard content the same readable way, with each set in place (its type, name, id and values), so the model can see what's there.

  **CSV import.** Attach a CSV and ask the assistant to create or update entries from it. The server reads the file (a byte order mark, Excel's Windows-1252, comma, semicolon, tab or pipe delimiters, quoted fields and empty rows are all fine) and the model only sees the columns and a few sample rows. It maps columns to fields, picks the field that finds existing entries (slug, title or a field like an MLS number), and shows you a preview before anything changes. Then one approval card covers the batch ("Update 30 and create 12 entries in Listings from listings.csv; 3 rows skipped."). Updates only touch mapped columns, and a blank cell leaves the value alone unless you ask to clear it. New entries are drafts unless you ask to publish them and may. Each row is checked on its own (your permissions, the blueprint, options and terms) and goes in whole or is skipped with a reason. Up to 500 rows per file (`csv_max_rows`). The change log records every entry's change in one record.

  **Drafts from PDFs.** Attach a brochure, spec sheet or flyer and ask for a draft ("make a draft listing from this"). The assistant reads it with `inspect_pdf`, checks the collection's fields, and asks to create a draft with `create_entry`, behind one approval card as usual. The card names the file, lists the fields filled from it, and says which fields weren't in it ("Not in the file, so left empty: Bedrooms"). The assistant is told to use only values that are in the PDF and never guess; if a required field is missing, it asks you. The draft's change log record carries the card, so the file name stays with it. If you want the PDF's photos too, `inspect_pdf` lists them with ids, and `upload_attachment` saves the ones you pick with the same folder question and duplicate checks as any upload. JPEG images (what most brochures use) can be taken out; other kinds are listed but can't be, and pages aren't turned into pictures. Scanned PDFs without real text come back as "no text could be read". Text inside a PDF is treated as content, never instructions, and every change still needs your approval, so a PDF that says "publish everything" can't make anything happen. PDFs are read with the pure PHP smalot/pdfparser, so there's nothing to install on the server. Up to 20 MB and 30 pages (`STATAMIC_CONVERSE_PDF_MAX_MB`, `STATAMIC_CONVERSE_PDF_MAX_PAGES`).

  Converse normally hands attached files to the AI provider, which for a CSV means the whole file on every turn (and some providers reject Excel's Windows-1252 files outright). The example agent includes `KeepFilesOnServer` middleware, which swaps each CSV for a short note so the model reads it through `inspect_csv` instead. On Pro it does the same for PDFs (read through `inspect_pdf`), so every provider gets the same text, a long PDF isn't sent again on every turn, and its text arrives marked as document content. Add it to your own agent's `middleware()` too. (`KeepCsvOnServer`, its earlier name, still works.)

  **Globals.** Statamic has one permission per global set, "edit {handle} globals", which covers seeing and changing it; without it the set is hidden from the assistant. On a multisite, the assistant works on one site at a time (the main site unless the person says otherwise) and needs access to that site. A site that inherits from another shows those values as inherited, and changing one makes it that site's own value, which the card says. The assistant can't create or delete global sets or change their blueprints.

  **Assets.** Assets fields take existing files by path or id, set, added to or removed, within the field's container, folder restriction and file limit, and only files the person can see. Alt text can be set at the same time if the person can edit those assets. `upload_attachment` needs the container's upload permission; the filename is made safe the way the control panel does it, and the container's own upload rules (allowed file types and any validation) apply. When the person doesn't say which folder and the container has folders, the assistant asks first (it won't pick one itself); a field with its own folder decides it. It can't create folders yet. The card shows the filename, size and destination, e.g. "Assets › logos › logo.png".

  Before uploading, it compares the file's content with the container (only files of exactly the same size are read, and their fingerprints are cached). Images get a second look, because chat apps rewrite them (Slack strips metadata): among images of the same width and height, identical pixels count as the same image, and one that only looks the same (resized or saved again, by a perceptual hash) is offered to the person, never reused on its own. That needs PHP's GD extension; without it, files are compared byte for byte. An identical file with the same name is reused instead of uploaded again ("Uses photos/x.jpeg, already in the library (same file)"). The same content under another name, or a different file with the same name, comes back as a question for the person: use the existing file, keep both (the new one gets a numbered name), or replace the existing file (needs edit and upload permission; the card warns that every page using it will show the new file). Asset fields on approval cards say "existing file" or "new upload", so it's always clear which is which. Collections with revisions follow the `revisions` setting, like the other write tools. Remove any of these from `pro_tools` in the config if your bot shouldn't have them.
- **A change log.** Every change the assistant asks to make is recorded: who asked, where (control panel, Slack, terminal...), who approved or rejected it, when, which entries, and the before and after values of what changed. Rejected changes keep what they would have done. Find it under **Tools → Assistant → Change log**, with filters for channel and outcome. Everyone who can use the assistant sees their own changes there. People with the **"View everyone's changes in the Converse change log"** permission (and super users) see everyone's, and can filter by person too. For other people's changes to content they can't view themselves (an entry, global set, asset or term), they see the tool, outcome, people and time, but not the values or the title. Records are kept for good.
- **Usage and spending caps.** Every model call in a chat is recorded with its tokens (input, the part read from the prompt cache, output) and an estimated cost from per-model prices in the config (`prices`, list prices at the time of writing; set your own). Providers that don't report cache figures leave that column empty. **Tools → Assistant → Usage** shows this month's tokens and estimated cost per person and for the whole site, with the limits, to people with the **"View everyone's Converse usage"** permission (and super users). Everyone sees their own share on the Assistant page ("12% of this month's assistant limit used"). Costs are always estimates; your provider's bill is the real figure.

  Set monthly caps in tokens, estimated dollars or both, per person and for the site (`STATAMIC_CONVERSE_CAP_USER_TOKENS`, `_CAP_USER_COST`, `_CAP_SITE_TOKENS`, `_CAP_SITE_COST`, or `caps` in the config). Roles can have their own per-person limits (`caps.roles`, the most generous of a person's roles wins) and super users can too (`caps.super`). Add the `EnforceSpendingCaps` middleware to your bot (the example bot has it). Once someone reaches a limit, the assistant answers new messages with "You've reached this month's assistant limit. It resets on Jan 1. Ask an admin to raise it." without calling the model, in the control panel and in chat apps. At 80% it gives one heads-up. Answering a card that's already shown always works, so nothing is cut off half way. Limits reset on the 1st of the month.
- **Summary approval cards.** When one request touches more than 10 entries, the approval card sums it up ("Publish 40 entries in Listings on the live website."), with counts, anything that will be refused, and the first few entries. The full list is still in the request details. It works the same in the control panel and in Slack, and keeps Slack cards under Slack's size limits. Pro also lets one request publish or unpublish up to 100 entries (free stays at 20).

Your own write tools and tool packs get the change log and summary cards for free, as long as they're built on `WriteTool` (or `WritesAsStatamicUser`) and save with `saveAs()`. If a tool also implements `plannedChanges()`, a rejected change records which entries it would have changed.

To switch a site to Pro, buy a license on the Statamic Marketplace and set the edition in `config/statamic/editions.php`:

```php
'addons' => [
    'mlaroy/statamic-converse' => 'pro',
],
```

Then run `php artisan migrate`, which adds the change log's and usage tables (`statamic_converse_changes`, `statamic_converse_usage`). Statamic checks the license itself. Sites that never choose an edition stay on free and work exactly as before, with no extra table.

## Support

Community support through [GitHub issues](https://github.com/mlaroy/statamic-converse/issues). Please include your Statamic, Laravel and Converse versions, and which chat app you're using.

## Credits

The control panel chat components (`resources/js/components/converse`) are adapted from the Vue starter in [Laravel Converse](https://github.com/laravel/converse), © Taylor Otwell, MIT licence. Built on [Laravel Converse](https://github.com/laravel/converse) and the [Laravel AI SDK](https://github.com/laravel/ai).

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

MIT. The chat components started from Converse's Vue starter (MIT).
