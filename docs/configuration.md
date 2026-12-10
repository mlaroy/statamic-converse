# Configuration

Every setting, the search index, and the things that aren't obvious until they bite. Back to the [README](../README.md).

## Settings

All optional, in `.env` (or publish `config/statamic-converse.php`):

| Variable | What it does | Default |
|---|---|---|
| `STATAMIC_CONVERSE_BOT` | The Converse bot the control panel chat talks to | none |
| `STATAMIC_CONVERSE_PROVIDER` | The AI provider for the example agent, e.g. `anthropic`. Set its key too: see [Choosing an AI provider](installation.md#choosing-an-ai-provider) | the AI SDK's default, `openai` |
| `STATAMIC_CONVERSE_NAV_LABEL` | The label of the item under Tools | `Assistant` |
| `STATAMIC_CONVERSE_NAV_ICON` | Its icon, any name from Statamic's icon set | `ai-chat-spark` |
| `STATAMIC_CONVERSE_CREATE_INDEX` | Let the add-on define the search index itself (the installer turns this on). Ignored if your search config already has an index with that name | `false` |
| `STATAMIC_CONVERSE_INDEX_COLLECTIONS` / `_FIELDS` / `_DRAFTS` | That index's collections (`*` for all), fields and whether it includes drafts | `*` / `title,content` / `true` |
| `STATAMIC_CONVERSE_CHANNELS` | Let the tools run in Slack or Telegram channels and groups, not only in direct messages. In a channel, several people's messages can end up in one turn, so leave this off unless you trust everyone there. The control panel and terminal aren't affected | `false` |
| `STATAMIC_CONVERSE_CARD_ARGUMENTS` | What approval cards show under the reason for the add-on's own tools, in Slack, Teams, Telegram and the control panel's Details: `none` (nothing; the reason already lists every change), `readable` (a short version, entries by title) or `raw` (the arguments as sent, with ids). A site's own tools always show theirs | `none` |
| `STATAMIC_CONVERSE_CAP_USER_TOKENS` / `_CAP_USER_COST` | Pro: each person's monthly limit in tokens or estimated US dollars. Empty means no limit | none |
| `STATAMIC_CONVERSE_CAP_SITE_TOKENS` / `_CAP_SITE_COST` | Pro: the whole site's monthly limit | none |
| `STATAMIC_CONVERSE_MARKDOWN_HTML` | Pro: let the assistant save raw HTML in Markdown fields. Off by default, so HTML is stripped and unsafe links dropped, the same as Bard. Turn it on only if everyone who approves changes will check the HTML | `false` |
| `STATAMIC_CONVERSE_SEARCH_INDEX` | A Statamic search index `search_entries` uses for text searches, so it can match content as well as titles. Results stay limited to collections the person can view. | none (titles and slugs) |

## Search index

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

## Good to know

Things that aren't obvious until they bite:

- **Restart the queue worker after changing `.env`.** A running worker keeps the settings it started with. A common symptom: Slack replies fail with `not_authed` because the worker started before the Slack token was added.
- **Blueprint changes reach the bot on its next message.** Statamic keeps blueprints in a per-request cache that a queue worker would otherwise hold on to, so the add-on starts each Converse job with a fresh one. You don't need to restart the worker after editing a blueprint. The model may still remember fields from earlier in a long chat, so a new chat is the surest way to see a big change.
- **Cached config.** If you run `php artisan config:cache` (most deploys do), `.env` changes only apply after `php artisan config:clear` or another `config:cache`.
- **Each message costs money.** Every reply calls your AI provider on your account. Converse limits each person to 10 messages a minute in the control panel chat by default. Pro adds usage reports and monthly spending caps (see [Pro](pro.md#usage-and-spending-caps)).
- **Prompt caching keeps replies cheaper.** Most of what each reply sends is the same every time: the instructions and the tool definitions. The example agent marks both for caching with the AI SDK's `#[CacheInstructions]` and `#[CacheToolDefinitions]` attributes, which Anthropic uses (cached input costs about a tenth). OpenAI, xAI and Gemini cache repeated prefixes on their own, so the main thing is to keep your agent's instructions the same from reply to reply (no dates or names in them).
- **What goes to the AI provider.** The messages people type, plus what the tools return: entry titles, statuses, URLs and field values. Fields hidden in the blueprint, and users' emails and passwords, are never sent. Check your provider's data terms before pointing it at private content.
- **Approvals expire after an hour,** and only the person who asked can click Approve or Reject. After an hour, ask again. Change it with Converse's `turns.approval_ttl` setting.
- **Direct messages only, by default.** In Slack or Teams channels, several people's messages can merge into one request, so the tools only work in DMs with the bot. Set `STATAMIC_CONVERSE_CHANNELS=true` to allow channels.
- **Scheduled posts can't change content.** If your bot posts on a schedule, it can read but never offer write tools, because no one is asking.
- **Collections with revisions:** publishing and unpublishing there are always refused, so those changes still go through review in the control panel. For your own write tools that edit fields, the `revisions` config option can save a working copy for review instead of refusing. Creating new drafts there is fine whatever that option says (Pro's `create_entry` and CSV imports), since a draft isn't live; publishing as part of a create or import is refused like any other publish.
- **What you approve is what runs.** When a card is shown, the add-on remembers exactly what it would do. If the content changes before someone clicks Approve (another editor saves the entry, a file with the same name turns up), nothing runs and the assistant says "This changed since you approved it", so it can ask again. This uses your cache store, so it needs one that's shared between the web server and the queue worker (`file`, `database` or `redis`). A request that would be refused completely gets no card at all; the assistant hears why and tells the person. The add-on's own tools always work this way. Your own tools do when they implement `plan()`, as the ones `make:converse-tool` generates do (see [Writing a safe tool](custom-tools.md#writing-a-safe-tool)).
- **The search index builds once, then keeps itself up to date** whenever entries are saved. If you change which fields it covers, rebuild it: `php please search:update <index>`.
- **Chat apps need a public HTTPS address.** Slack and the others send messages to your site, so `*.test` sites can't receive them. Locally, share the site with `herd share`, Expose or ngrok. Free share addresses usually change each time they start, so the chat app's settings need updating when that happens.
- **Two names for the same person.** In Slack, the bot acts as whoever linked that Slack account. A shared Slack login means a shared Statamic user, so link personal accounts only.
- **Converse's chat app drivers, with three small fixes.** Slack, Teams and Telegram run on thin subclasses of Converse's own drivers. If your app extends one of those drivers too, see [Chat apps](chat-apps.md#good-to-know-for-chat-apps).
