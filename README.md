# Converse for Statamic

Manage your Statamic content from Slack, Telegram and the control panel, with a person approving every change.

Converse for Statamic brings [Laravel Converse](https://github.com/laravel/converse) into Statamic. Your editors chat with your site's AI assistant in the control panel, on a page under **Tools → Assistant** built with Statamic's own UI components. Once they link their accounts, they can do the same from Slack, Telegram and the other chat apps Converse supports. The assistant finds and reads content, and asks before it changes anything.

<!-- screenshot: hero (the control panel chat with an approval card) -->

## What it does

- Approval cards everywhere. Nothing changes until someone clicks Approve, in the control panel, Slack, Telegram or Teams.
- It acts as a real Statamic user: the one signed in to the control panel or the terminal, or the one who linked that chat account. It has their control panel permissions and saves changes as them (`updated_by`).
- Direct messages only, by default. In chat app channels it won't change content unless you turn that on.
- What you approve is what runs. If the entry changes before the click, nothing happens and the assistant asks again.
- Basic tools to search, read, publish and unpublish entries, and `php please make:converse-tool` to write your own safe tools.
- A tool registry, so other packages can add tools to your bot.

It ships no agent of its own. Your site registers its bot and decides what it can do. The installer can add an example one to start from.

<!-- diagram: flow (message → assistant → approval card → change saved as the person) -->

## Free and Pro

The free edition has everything above: the control panel chat, the chat apps, linked accounts, approvals, the basic tools and your own tools.

Pro adds:

- content tools to create and edit entries, Bard fields and their sets, assets and uploads (with duplicate detection), globals and taxonomy terms;
- CSV imports, with a preview before anything changes;
- drafts from PDFs, such as a brochure or spec sheet;
- summary approval cards for big batches;
- a change log of everything the assistant asked to do, with before and after values;
- usage reports and monthly spending caps.

## Requirements

- Statamic 6, Laravel 13.38 or later, PHP 8.4
- A database (SQLite is enough; your content and users stay flat-file)
- A queue and a running worker for Slack, Telegram and Teams (the control panel chat works without one)
- An AI provider key, such as OpenAI or Anthropic

The full list is in the [installation guide](https://github.com/mlaroy/statamic-converse/blob/main/docs/installation.md#requirements).

## Quick start

```bash
composer require mlaroy/statamic-converse
php please statamic-converse:install
```

The installer asks for your AI provider and its key, can add the example "assistant" bot, sets up search and runs the migrations. Accept its suggestions for the quickest start. Then sign in to the control panel as a super user and open **Tools → Assistant**. Ask "What pages are on the site?", then "Unpublish the About page" to see an approval card.

To let other people use it, give their role the "Use the Converse assistant" permission.

Next steps: [installation](https://github.com/mlaroy/statamic-converse/blob/main/docs/installation.md) (providers, flat-file sites, registering your own bot), [Slack and the other chat apps](https://github.com/mlaroy/statamic-converse/blob/main/docs/chat-apps.md). If you're choosing a provider other than OpenAI, see [Choosing an AI provider](https://github.com/mlaroy/statamic-converse/blob/main/docs/installation.md#choosing-an-ai-provider).

## Good to know

- **Each message costs money.** Every reply calls your AI provider on your account. Converse limits each person to 10 messages a minute in the control panel chat by default.
- **What goes to the AI provider.** The messages people type, plus what the tools return: entry titles, statuses, URLs and field values. Fields hidden in the blueprint, and users' emails and passwords, are never sent. Check your provider's data terms before pointing it at private content.
- **Direct messages only, by default.** In Slack or Teams channels, several people's messages can merge into one request, so the tools only work in DMs with the bot. Set `STATAMIC_CONVERSE_CHANNELS=true` to allow channels.
- **Approvals expire after an hour,** and only the person who asked can click Approve or Reject.
- **Chat apps need a public HTTPS address.** Slack and the others send messages to your site, so `*.test` sites can't receive them without a share tool such as `herd share`.

More in [configuration](https://github.com/mlaroy/statamic-converse/blob/main/docs/configuration.md#good-to-know).

## Status

This is an early release (0.x). It works, it has a full test suite, and it's been used end to end in the control panel, Slack and Telegram, but expect changes as Laravel Converse itself matures (it's at 1.1). Until 1.0, minor versions may include breaking changes; the [changelog](https://github.com/mlaroy/statamic-converse/blob/main/CHANGELOG.md) will say so.

Current limits:

- The basic tools cover finding, reading, publishing and unpublishing entries. Editing fields and Bard content is up to the tools you write, or Pro.
- Teams uses the same linked-account code as Slack and Telegram, but hasn't been tested in a live environment yet.

## Documentation

- [Installation](https://github.com/mlaroy/statamic-converse/blob/main/docs/installation.md): requirements, the installer, AI providers, flat-file sites, registering a bot, the permission
- [Chat apps](https://github.com/mlaroy/statamic-converse/blob/main/docs/chat-apps.md): Slack step by step, Telegram and Teams, linked accounts
- [Configuration](https://github.com/mlaroy/statamic-converse/blob/main/docs/configuration.md): every setting, the search index, and everything else that's good to know
- [Custom tools](https://github.com/mlaroy/statamic-converse/blob/main/docs/custom-tools.md): writing a safe tool, read-only tools, the basic tools, tool packs

## Support

Community support through [GitHub issues](https://github.com/mlaroy/statamic-converse/issues). Please include your Statamic, Laravel and Converse versions, and which chat app you're using.

## Credits

The control panel chat components (`resources/js/components/converse`) are adapted from the Vue starter in [Laravel Converse](https://github.com/laravel/converse), © Taylor Otwell, MIT licence. Built on [Laravel Converse](https://github.com/laravel/converse) and the [Laravel AI SDK](https://github.com/laravel/ai).

## Contributing

See [CONTRIBUTING.md](https://github.com/mlaroy/statamic-converse/blob/main/CONTRIBUTING.md).

## License

MIT. The chat components started from Converse's Vue starter (MIT).
