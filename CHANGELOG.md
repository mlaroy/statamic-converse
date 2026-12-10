# Changelog

## Unreleased

- README: rewritten as a short overview for the Statamic Marketplace. The setup and technical detail moved, unchanged, to `docs/` (installation, chat apps, configuration, custom tools).
- Fixed: a Slack button click only counts as coming from a direct message when its channel id is a DM id (starting with "D"). The channel's name alone ("directmessage") is no longer trusted.
- Fixed: with `STATAMIC_CONVERSE_CARD_ARGUMENTS=readable`, approval cards and the control panel's Details only name entries (title and slug) the person can view. Others stay as their id, so the readable view can't be used to learn titles of entries someone can't open.
- Fixed: a site's or a tool pack's own write tools show their arguments on approval cards again, as the README says. Only the add-on's own tools hide them.
- `make:converse-tool` now generates a working example that changes one field on one entry, with `plan()` and `approvedPlanProblem()`, so your own tools get "what you approve is what runs" and no card for a change that would be refused. Its approval card names the entry and shows old → new.
- `make:converse-tool --read` generates a read-only tool that needs no approval and only sees entries the person can view.
- README: how `plan()` and `approvedPlanProblem()` work in your own tools, how to make a read-only tool, and that "what you approve is what runs" covers your own tools when they implement `plan()`.
- Telegram approval cards list each change on its own line. Telegram runs a table cell's lines together, so a reason over several lines now goes below the table.
- README: how the add-on's small subclasses of Converse's Slack, Teams and Telegram drivers work, and how to extend them if your app has its own.
- Fixed: some Slack files (PDFs, for example) failed to download with "status [302]", because Slack sends them on to a signed slack-files.com address. The add-on's Slack driver follows that redirect, at most twice, only to Slack's own file hosts, and sends the bot token only to Slack's API file host.
- Approval cards no longer show the tool's raw arguments (entry ids) under the reason, which already lists every change: in Slack, Teams and Telegram, and in the control panel, where Details is hidden for the add-on's own tools. `STATAMIC_CONVERSE_CARD_ARGUMENTS=readable` shows a short version with entries by title everywhere (the control panel's Details fetches it), `raw` shows them as before. A site's own tools always show their arguments.
- The new `AnswerFailedApprovals` bot middleware tells the person if answering a chat app approval card fails, and says when the approved change itself went through.
- The example agent caches its instructions and tool definitions (`#[CacheInstructions]`, `#[CacheToolDefinitions]`), so Anthropic bills most of each reply's input at the cached rate.
- What you approve is what runs. Each card's plan is remembered, and if the content changed before the approval, nothing runs and the assistant says so. A request that would be refused completely gets no card; the assistant hears why instead.
- Approval cards cut one very long line short (with how many characters are left) instead of dropping it.
- `search_entries` falls back to matching titles and slugs directly when the search index finds nothing (an index can be out of date), and says so in its result.
- Drag files onto the control panel chat to attach them, anywhere in the chat. They go through the same checks as the paperclip (file types, size and how many), with the same messages for files that can't be attached.
- Answered approvals stay in the chat as a short line where the card was ("Approved: Publish 1 entry on the live website"), with who and when on hover, and they're still there after a reload.
- The approval card's Details toggle is a Statamic button with a chevron and the control panel's own focus ring, instead of the browser's default disclosure triangle.
- On a queue worker, each Converse job starts with a fresh Statamic cache, so blueprints edited while the worker runs reach the bot without a restart.

## 0.1.4 (unreleased)

- Fixed: Approve and Reject buttons in Slack direct messages. Converse 1.1's Slack driver doesn't mark a button click from a DM as a direct message, so the add-on answered "I only work in direct messages" and the change never ran. The add-on now registers a small subclass of Converse's Slack driver that marks those clicks correctly. If your app also extends Converse's `slack` driver, extend `Cascadia\StatamicConverse\Support\SlackDriver` instead.

## 0.1.3 (2026-12-09)

- Long approval messages are shortened to fit every chat app. Slack refuses a card over 2000 characters, so a big batch with long titles never reached Slack. The list of entries now ends with "…and N more" when it would be too long; the first and last lines are kept.

## 0.1.2 (2026-12-08)

- Without an API key for the chosen provider, the Assistant page says so before anyone types: super users see which `.env` variable to set, everyone else is told to ask their site administrator.
- A failed reply now says why instead of "An error occurred.": a rejected key, no credit, a usage limit, or the provider not responding. Editors get a plain "try again" message; super users get the details. No keys or raw provider responses are ever shown.

## 0.1.1 (2026-12-08)

- README: status and known limits, support channel, credits.
- LICENSE: notice for the chat components adapted from Laravel Converse (MIT).
- Account linking reads the signed-in user from the control panel's guard, so it also works when that isn't the app's default guard.
- composer.json requires Laravel 13.38 directly; the package zip leaves out tests and build config.

## 0.1.0 (2026-12-08)

First release, a proof of concept.

- Control panel chat under Tools → Assistant, on Statamic's UI components, for a configurable Converse bot.
- A `cp` Converse web connection behind `web`, `auth` and the "use converse assistant" permission.
- Migrations for the Laravel AI SDK and Converse tables, with string user ids for Statamic users.
- Safety layer for write tools (`WriteTool`, `WritesAsStatamicUser`): approval always, runs as the acting Statamic user with Statamic's entry policies, saves `updated_by`, refuses or saves a working copy on collections with revisions.
- The example agent uses `STATAMIC_CONVERSE_PROVIDER` when set, otherwise the AI SDK's default (OpenAI).
- `STATAMIC_CONVERSE_NAV_LABEL` and `STATAMIC_CONVERSE_NAV_ICON` set the control panel item's label and icon.
- `php please statamic-converse:install`: an interactive setup for the provider and key, bot, menu item, search index and migrations.
- The add-on can define its own search index (`STATAMIC_CONVERSE_CREATE_INDEX` and friends).
- `STATAMIC_CONVERSE_SEARCH_INDEX`: an optional Statamic search index that `search_entries` uses for text searches, so it can match content as well as titles.
- Connect Slack, Telegram and other chat accounts to flat-file or database Statamic users: a connect page (CP login if needed), and a `StatamicAccount` link record for flat-file users.
- Acting user per connection: the signed-in user on web and terminal connections, linked accounts on Slack, Telegram and the rest.
- Tools: `search_entries`, `get_entry`, `publish_entries`, `unpublish_entries`.
- Tool registry that other packages can add tools to.
- `php please make:converse-tool`, and an example agent and `routes/bot.php` to publish.

### Security

- The CP shows approval reasons, errors and notices as plain text. Statamic's `Description` and `Alert` render their `text` prop as HTML, so dynamic text now goes in their slots.
- Write tools aren't offered on scheduled or prompted turns, where nobody asked and anyone could approve. When no one can be resolved, the approval card says the change can't run.
- On chat apps the tools only work in direct messages. `STATAMIC_CONVERSE_CHANNELS=true` allows channels.
- Only the add-on's CP connection and the terminal can name an application user, and a web owner's type must be a Statamic user (or the app's user model).
- `search_entries` checks Statamic's entry policy for every result, in both the index and the title search, so multisite users only find entries on sites they can access.
- A slug, URL or title that matches more than one entry is refused, with the matches and their ids. Approval cards show each entry's collection, and its site on multisite.
- The connect page shows the chat account's platform, username and account id, and warns against links someone else sent.
- **Linked accounts** in the CP (from the Assistant page): people see the chat accounts linked to them and can unlink any. Only their own.
- Deleting a Statamic user removes their linked chat accounts and their `statamic_converse_accounts` row.
- Tool messages name a user by name, or by id when they have none, never by email.
- `get_entry` leaves out fields hidden in the blueprint, as well as `updated_by` and `updated_at`.
- The installer's `.env` writer refuses values with line breaks, and reads back escaped double-quoted values correctly.
