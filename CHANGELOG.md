# Changelog

## 0.2.0 (2026-12-10)

This release adds editions: the free edition, and Pro. Existing sites stay on the free edition until they switch (see docs/pro.md).

- README: rewritten as a short overview for the Statamic Marketplace. The setup and technical detail moved, unchanged, to `docs/` (installation, chat apps, configuration, custom tools, and Pro in `docs/pro.md`).
- Pro: fixed `create_entry` and CSV imports refusing new entries in a dated collection ("Not a valid date") unless a date was given. A new entry without one gets today's date, as in the control panel.
- Pro: in the change log, people who can see everyone's changes now see the values of global set changes when they can edit that set. Before, only super users and people who can configure globals could.
- Pro: in the change log, a change that didn't go through no longer shows its error to people who see everyone's changes but can't view the content it's about (the error can name entries). They see that it didn't go through instead.
- Pro: a CSV column named `_row` no longer overwrites the row numbers the import reports; it's read as `_row 2`.
- Pro: the note that tells the model a CSV or PDF is kept on the server quotes the file name safely, so a name with quotes, brackets or line breaks can't add text of its own to the model's instructions.
- Fixed: a Slack button click only counts as coming from a direct message when its channel id is a DM id (starting with "D"). The channel's name alone ("directmessage") is no longer trusted.
- Pro: summary cards for big batches only say "Every entry is listed in full in the request details" when they are, with `STATAMIC_CONVERSE_CARD_ARGUMENTS=raw`. With the default (`none`) or `readable` the details don't list every entry, so the card no longer claims they do.
- Pro: fixed spending caps letting a capped person carry on by replying "ok" or "yes". Those count as answering a card only while one is really waiting in that chat; otherwise the cap applies as usual.
- Pro, security: Markdown fields could still get raw HTML through the cleanup when it was dressed up as code (an escaped backtick, `~~~` in the middle of a line) or rebuilt from pieces. What counts as code is now decided by the same Markdown parser Statamic renders with, and the result is checked again before it's saved. Links with brackets in their text lose unsafe addresses too.
- Fixed: with `STATAMIC_CONVERSE_CARD_ARGUMENTS=readable`, approval cards and the control panel's Details only name entries (title and slug) the person can view. Others stay as their id, so the readable view can't be used to learn titles of entries someone can't open.
- Fixed: a site's or a tool pack's own write tools show their arguments on approval cards again, as the README says. Only the add-on's own tools hide them.
- Approval cards, CSV previews and the change log show big numbers with thousands separators (Price: 699,000). Numbers under 10,000, such as years, stay as they are.
- Pro: uploads recognise the same picture even when a chat app changed the file (Slack strips image metadata, so the bytes differ). Identical pixels count as the same image and it's reused ("already in the library (same image)"); a picture that only looks the same (resized or saved again) is never reused without asking. Uses GD; without it, files are compared byte for byte as before.
- `make:converse-tool` now generates a working example that changes one field on one entry, with `plan()` and `approvedPlanProblem()`, so your own tools get "what you approve is what runs" and no card for a change that would be refused. Its approval card names the entry and shows old → new.
- `make:converse-tool --read` generates a read-only tool that needs no approval and only sees entries the person can view.
- README: how `plan()` and `approvedPlanProblem()` work in your own tools, how to make a read-only tool, and that "what you approve is what runs" covers your own tools when they implement `plan()`.
- Telegram approval cards list each change on its own line. Telegram runs a table cell's lines together, so a reason over several lines now goes below the table.
- README: how the add-on's small subclasses of Converse's Slack, Teams and Telegram drivers work, and how to extend them if your app has its own.
- Fixed: some Slack files (PDFs, for example) failed to download with "status [302]", because Slack sends them on to a signed slack-files.com address. The add-on's Slack driver follows that redirect, at most twice, only to Slack's own file hosts, and sends the bot token only to Slack's API file host.
- Approval cards no longer show the tool's raw arguments (entry ids) under the reason, which already lists every change: in Slack, Teams and Telegram, and in the control panel, where Details is hidden for the add-on's own tools. `STATAMIC_CONVERSE_CARD_ARGUMENTS=readable` shows a short version with entries by title everywhere (the control panel's Details fetches it), `raw` shows them as before. A site's own tools always show their arguments.
- The new `AnswerFailedApprovals` bot middleware tells the person if answering a chat app approval card fails, and says when the approved change itself went through.
- Pro: usage and spending caps. Every model call's tokens (input, cached input, output) and estimated cost are recorded; a Usage page shows this month's per person and for the site; each person sees their share on the Assistant page. Monthly caps in tokens or estimated dollars, per person (with role and super user overrides) and per site, through the `EnforceSpendingCaps` bot middleware, with one heads-up at 80%. Answering a card that's already shown always works.
- The example agent caches its instructions and tool definitions (`#[CacheInstructions]`, `#[CacheToolDefinitions]`).
- Pro: drafts from PDFs. `inspect_pdf` reads a PDF attached in the chat on the server (text per page and its images); `create_entry` takes `from_file` and `not_in_file`, so the card names the file, the fields filled from it and the ones it didn't have. JPEG images in a PDF can be saved with `upload_attachment`. PDFs over 20 MB or 30 pages are refused (both configurable).
- `KeepCsvOnServer` is now `KeepFilesOnServer` (the old name still works) and, on Pro, keeps PDFs on the server too.
- Approval cards cut one very long line short (with how many characters are left) instead of dropping it.
- What you approve is what runs. Each card's plan is remembered, and if the content changed before the approval (another save, a new file with the same name, a CSV row that now matches), nothing runs and the assistant says so. A request that would be refused completely gets no card; the assistant hears why instead.
- Pro: Markdown fields have raw HTML stripped and unsafe links removed, like Bard (`STATAMIC_CONVERSE_MARKDOWN_HTML` allows raw HTML). Cards flag text with HTML, scripts or links and list the links, show new values in full up to 800 characters, list Bard link targets, and CSV cards name every row with HTML or links.
- Pro: in the change log, people who can see everyone's changes don't see values or titles for content they can't view themselves.
- Pro: drafts can be created in collections with revisions (also from a CSV); publishing as part of a create or import is refused there, like any publish.

- `search_entries` falls back to matching titles and slugs directly when the search index finds nothing (an index can be out of date), and says so in its result.
- Drag files onto the control panel chat to attach them, anywhere in the chat. They go through the same checks as the paperclip (file types, size and how many), with the same messages for files that can't be attached.
- Answered approvals stay in the chat as a short line where the card was ("Approved: Publish 1 entry on the live website"), with who and when on hover, and they're still there after a reload.
- The approval card's Details toggle is a Statamic button with a chevron and the control panel's own focus ring, instead of the browser's default disclosure triangle.
- The add-on now has two editions, free (the default) and Pro. Sites that don't choose one stay on free and behave exactly as in 0.1.2.
- Pro: a change log. Every approved or rejected change from the assistant is recorded with who asked, the channel, who decided, which entries and their before and after values. A new page under Tools → Assistant lists them, newest first, with filters for person, channel and outcome, behind a new "View the Converse change log" permission. Its table comes with a Pro only migration.
- Pro: summary approval cards. A request that touches more than 10 entries gets a short summary card in the control panel and in Slack, with counts, anything that will be refused and the first few entries. Pro also raises the publish and unpublish limit from 20 to 100 entries per request.
- Pro: content tools. `create_entry` (always a draft), `update_entry_fields` (simple fieldtypes), `create_term`, `rename_term` and `tag_entries` (add or remove terms on a batch of entries), plus `describe_collection` and `list_terms` to help the model use them. Values are checked against the blueprint the way the control panel checks them. Free sites don't get these tools.
- Pro: rich text and files. Bard fields take Markdown (only the formatting each field offers; fields with sets can be added to but not replaced), Assets fields take existing files with the field's own rules, `search_assets` finds files, `list_chat_files` lists what was attached in the chat, and `upload_attachment` saves an image or PDF from the chat as an asset and can put it on an entry, all through approval cards.
- Pro: everyone who can use the assistant sees their own changes in the change log. The "view converse changes" permission now means seeing everyone's.
- Pro: globals. `list_globals`, `get_globals` and `update_global_fields` read and change global sets with the same field types and checks as entries, one site at a time, with inherited values marked and the change log linking to the set.
- Pro: options read as people know them. Cards, previews and the change log show option labels ("For sale → Pending") and term titles, and options can be given by label or value in any case, in chat and in CSV cells.
- Pro: editing Bard sets. `update_entry_fields` and `update_global_fields` take a `sets` option to change a set's values, add a set at a position, remove one or move one, with the set's own fields checked like any other and everything else left as it was.
- Pro: CSV import. `inspect_csv`, `preview_csv_import` and `import_csv` create and update entries from a CSV attached in the chat, read on the server, with a preview first and one approval for the batch. Drafts by default, mapped columns only, blank cells kept unless asked, per-row checks with reasons for skipped rows, and every entry's change in the change log.
- Pro: `update_asset_fields` edits an existing asset's own fields, such as alt text or a caption.
- Pro: uploads from the chat check the library for the same file first. An identical file is reused; a matching name or matching content is turned into a question (use the existing file, keep both, or replace). Cards say "existing file" or "new upload".
- Pro: `upload_attachment` asks which folder to use when the person didn't say and the container has folders, with `list_asset_folders` to list them. The card shows the destination as a path.
- Pro: `get_entry` shows Bard content as readable text with each set in place (type, name, id and its values; nested content summarised).
- `get_entry` lists every field in the entry's blueprint, empty ones included, so the bot doesn't mistake an empty field for a missing one.
- On a queue worker, each Converse job starts with a fresh Statamic cache, so blueprints edited while the worker runs reach the bot without a restart.
- Write tools can describe what they plan to change with `plannedChanges()`, so a rejected change still records which entries it would have touched. The publish tools do.

## 0.1.4 (2026-12-10)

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
