# Changelog

## Unreleased

First release, a proof of concept.

- Control panel chat under Tools → Assistant, on Statamic's UI components, for a configurable Converse bot.
- A `cp` Converse web connection behind `web`, `auth` and the "use converse assistant" permission.
- Migrations for the Laravel AI SDK and Converse tables, with string user ids for Statamic users.
- Safety layer for write tools (`WriteTool`, `WritesAsStatamicUser`): approval always, runs as the acting Statamic user with Statamic's entry policies, saves `updated_by`, refuses or saves a working copy on collections with revisions.
- The example agent picks its AI provider from `STATAMIC_CONVERSE_PROVIDER`, or the first provider with an API key set (the AI SDK otherwise defaults to OpenAI).
- Acting user per connection: the signed-in user on web and terminal connections, linked accounts on Slack, Telegram and the rest.
- Tools: `search_entries`, `get_entry`, `publish_entries`, `unpublish_entries`.
- Tool registry that other packages can add tools to.
- `php please make:converse-tool`, and an example agent and `routes/bot.php` to publish.
