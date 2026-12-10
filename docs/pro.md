# Pro edition

Everything Pro adds to Converse for Statamic, in detail, and how to switch a site to it. Back to the [README](../README.md).

Converse for Statamic has a free edition and a Pro edition. Everything in the free edition is in both. Pro adds:

- [Content tools](#content-tools), with [Bard](#bard), [assets and uploads](#assets), [globals](#globals) and terms
- [CSV imports](#csv-import)
- [Drafts from PDFs](#drafts-from-pdfs)
- [Summary approval cards](#summary-approval-cards) for big batches
- [A change log](#change-log)
- [Usage and spending caps](#usage-and-spending-caps)

## Switching a site to Pro

To switch a site to Pro, buy a license on the Statamic Marketplace and set the edition in `config/statamic/editions.php`:

```php
'addons' => [
    'mlaroy/statamic-converse' => 'pro',
],
```

Then run `php artisan migrate`, which adds the change log's and usage tables (`statamic_converse_changes`, `statamic_converse_usage`). Statamic checks the license itself. Sites that never choose an edition stay on free and work exactly as before, with no extra table.

## Content tools

The assistant can create and edit content, always through an approval card and only as far as the person's own control panel permissions go:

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

Remove any of these from `pro_tools` in the config if your bot shouldn't have them.

### Text that could carry code

Markdown fields get the same treatment as Bard: raw HTML is stripped and links with unsafe addresses (like `javascript:`) lose them, unless you set `STATAMIC_CONVERSE_MARKDOWN_HTML=true`. Text and textarea values are saved as written, since templates normally escape them, but the card says when one contains HTML, a script, event attributes or links, and lists the links. New values show in full on the card up to 800 characters, then "+N more characters". CSV cards name every row that contains HTML or links, even past the rows they list.

Values the blueprint rejects (a missing required field, a word where a number goes, an option that doesn't exist) come back as a plain refusal, and nothing changes.

### Bard

The model writes Markdown, which goes through Statamic's Markdown parser (raw HTML is stripped and unsafe links dropped) and then Statamic's own conversion to Bard's format. It can only use the formatting the field's toolbar offers; anything else, like a heading level or a table the field doesn't have, is refused by name. If a field already has sets, it won't replace the whole field, so nothing is lost; it can add text at the start or end instead. Sets themselves are changed one operation at a time with the `sets` option of `update_entry_fields` and `update_global_fields`: change a set's own values, add a set of an allowed type at a position ("after paragraph 2", "start", "before" another set), remove one, or move one. A set's fields follow the same fieldtypes and checks as any other field, and nothing else in the field changes. The card says exactly what happens, e.g. "Callout set (id abc123): Text: old → new" or "Add Callout set after paragraph 2". Fields that save HTML get HTML. The approval card shows the start of the old and new text and lists every link in the new text, and the change log keeps it as readable text. Links and images only keep safe addresses (web, email, phone, `statamic://`, relative links and anchors). `get_entry` shows Bard content the same readable way, with each set in place (its type, name, id and values), so the model can see what's there.

### Assets

Assets fields take existing files by path or id, set, added to or removed, within the field's container, folder restriction and file limit, and only files the person can see. Alt text can be set at the same time if the person can edit those assets. `upload_attachment` needs the container's upload permission; the filename is made safe the way the control panel does it, and the container's own upload rules (allowed file types and any validation) apply. When the person doesn't say which folder and the container has folders, the assistant asks first (it won't pick one itself); a field with its own folder decides it. It can't create folders yet. The card shows the filename, size and destination, e.g. "Assets › logos › logo.png".

Before uploading, it compares the file's content with the container (only files of exactly the same size are read, and their fingerprints are cached). Images get a second look, because chat apps rewrite them (Slack strips metadata): among images of the same width and height, identical pixels count as the same image, and one that only looks the same (resized or saved again, by a perceptual hash) is offered to the person, never reused on its own. That needs PHP's GD extension; without it, files are compared byte for byte. An identical file with the same name is reused instead of uploaded again ("Uses photos/x.jpeg, already in the library (same file)"). The same content under another name, or a different file with the same name, comes back as a question for the person: use the existing file, keep both (the new one gets a numbered name), or replace the existing file (needs edit and upload permission; the card warns that every page using it will show the new file). Asset fields on approval cards say "existing file" or "new upload", so it's always clear which is which. Collections with revisions follow the `revisions` setting, like the other write tools.

### Globals

Statamic has one permission per global set, "edit {handle} globals", which covers seeing and changing it; without it the set is hidden from the assistant. On a multisite, the assistant works on one site at a time (the main site unless the person says otherwise) and needs access to that site. A site that inherits from another shows those values as inherited, and changing one makes it that site's own value, which the card says. The assistant can't create or delete global sets or change their blueprints.

## CSV import

Attach a CSV and ask the assistant to create or update entries from it. The server reads the file (a byte order mark, Excel's Windows-1252, comma, semicolon, tab or pipe delimiters, quoted fields and empty rows are all fine) and the model only sees the columns and a few sample rows. It maps columns to fields, picks the field that finds existing entries (slug, title or a field like an MLS number), and shows you a preview before anything changes. Then one approval card covers the batch ("Update 30 and create 12 entries in Listings from listings.csv; 3 rows skipped."). Updates only touch mapped columns, and a blank cell leaves the value alone unless you ask to clear it. New entries are drafts unless you ask to publish them and may. Each row is checked on its own (your permissions, the blueprint, options and terms) and goes in whole or is skipped with a reason. Up to 500 rows per file (`csv_max_rows`). The change log records every entry's change in one record.

Converse normally hands attached files to the AI provider, which for a CSV means the whole file on every turn (and some providers reject Excel's Windows-1252 files outright). The example agent includes `KeepFilesOnServer` middleware, which swaps each CSV for a short note so the model reads it through `inspect_csv` instead. On Pro it does the same for PDFs (read through `inspect_pdf`), so every provider gets the same text, a long PDF isn't sent again on every turn, and its text arrives marked as document content. Add it to your own agent's `middleware()` too. (`KeepCsvOnServer`, its earlier name, still works.)

## Drafts from PDFs

Attach a brochure, spec sheet or flyer and ask for a draft ("make a draft listing from this"). The assistant reads it with `inspect_pdf`, checks the collection's fields, and asks to create a draft with `create_entry`, behind one approval card as usual. The card names the file, lists the fields filled from it, and says which fields weren't in it ("Not in the file, so left empty: Bedrooms"). The assistant is told to use only values that are in the PDF and never guess; if a required field is missing, it asks you. The draft's change log record carries the card, so the file name stays with it. If you want the PDF's photos too, `inspect_pdf` lists them with ids, and `upload_attachment` saves the ones you pick with the same folder question and duplicate checks as any upload. JPEG images (what most brochures use) can be taken out; other kinds are listed but can't be, and pages aren't turned into pictures. Scanned PDFs without real text come back as "no text could be read". Text inside a PDF is treated as content, never instructions, and every change still needs your approval, so a PDF that says "publish everything" can't make anything happen. PDFs are read with the pure PHP smalot/pdfparser, so there's nothing to install on the server. Up to 20 MB and 30 pages (`STATAMIC_CONVERSE_PDF_MAX_MB`, `STATAMIC_CONVERSE_PDF_MAX_PAGES`).

## Summary approval cards

When one request touches more than 10 entries, the approval card sums it up ("Publish 40 entries in Listings on the live website."), with counts, anything that will be refused, and the first few entries. The full list is still in the request details. It works the same in the control panel and in Slack, and keeps Slack cards under Slack's size limits. Pro also lets one request publish or unpublish up to 100 entries (free stays at 20).

## Change log

Every change the assistant asks to make is recorded: who asked, where (control panel, Slack, terminal...), who approved or rejected it, when, which entries, and the before and after values of what changed. Rejected changes keep what they would have done. Find it under **Tools → Assistant → Change log**, with filters for channel and outcome. Everyone who can use the assistant sees their own changes there. People with the **"View everyone's changes in the Converse change log"** permission (and super users) see everyone's, and can filter by person too. For other people's changes to content they can't view themselves (an entry, global set, asset or term), they see the tool, outcome, people and time, but not the values or the title. Records are kept for good.

## Usage and spending caps

Every model call in a chat is recorded with its tokens (input, the part read from the prompt cache, output) and an estimated cost from per-model prices in the config (`prices`, list prices at the time of writing; set your own). Providers that don't report cache figures leave that column empty. **Tools → Assistant → Usage** shows this month's tokens and estimated cost per person and for the whole site, with the limits, to people with the **"View everyone's Converse usage"** permission (and super users). Everyone sees their own share on the Assistant page ("12% of this month's assistant limit used"). Costs are always estimates; your provider's bill is the real figure.

Set monthly caps in tokens, estimated dollars or both, per person and for the site (`STATAMIC_CONVERSE_CAP_USER_TOKENS`, `_CAP_USER_COST`, `_CAP_SITE_TOKENS`, `_CAP_SITE_COST`, or `caps` in the config). Roles can have their own per-person limits (`caps.roles`, the most generous of a person's roles wins) and super users can too (`caps.super`). Add the `EnforceSpendingCaps` middleware to your bot (the example bot has it). Once someone reaches a limit, the assistant answers new messages with "You've reached this month's assistant limit. It resets on Jan 1. Ask an admin to raise it." without calling the model, in the control panel and in chat apps. At 80% it gives one heads-up. Answering a card that's already shown always works, so nothing is cut off half way. Limits reset on the 1st of the month.

## Your own tools

Your own write tools and tool packs get the change log and summary cards for free, as long as they're built on `WriteTool` (or `WritesAsStatamicUser`) and save with `saveAs()`. If a tool also implements `plannedChanges()`, a rejected change records which entries it would have changed.

## Pro settings

These are in the [settings table](configuration.md#settings) too.

| Variable | What it does | Default |
|---|---|---|
| `STATAMIC_CONVERSE_CAP_USER_TOKENS` / `_CAP_USER_COST` | Pro: each person's monthly limit in tokens or estimated US dollars. Empty means no limit | none |
| `STATAMIC_CONVERSE_CAP_SITE_TOKENS` / `_CAP_SITE_COST` | Pro: the whole site's monthly limit | none |
| `STATAMIC_CONVERSE_MARKDOWN_HTML` | Pro: let the assistant save raw HTML in Markdown fields. Off by default, so HTML is stripped and unsafe links dropped, the same as Bard. Turn it on only if everyone who approves changes will check the HTML | `false` |
