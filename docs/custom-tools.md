# Custom tools

How to write your own tools safely, what the built-in tools do, and how other packages can add tools. Back to the [README](../README.md).

## Writing a safe tool

```bash
php please make:converse-tool UpdateEntryTitle
```

This creates `app/Ai/Tools/UpdateEntryTitle.php`, extending `Cascadia\StatamicConverse\Tools\WriteTool`. As generated, it's a small working example that changes one field (the title) on one entry, so you can try it straight away and then make it your own. Add it to your agent's `tools()` (see [Registering a bot](installation.md#registering-a-bot)). A write tool:

- **always needs approval.** `shouldRequestApproval()` is final and ignores `withoutApproval()`. You write `approvalReason()`, which is shown on the approval card; say exactly what will change, e.g. `Price: $500,000 → $525,000`.
- **runs as the person asking.** `actingUser()` returns their Statamic user, or throws `CannotActException` with a reason the bot can pass on.
- **checks the control panel's own permissions.** `refusal($user, $entry, ['edit', 'publish'])` runs Statamic's entry policies and returns why not, or null.
- **saves as that person.** `saveAs($entry, $user)` sets `updated_by`. On the Pro edition, it's also how the change lands in the [change log](pro.md#change-log) with its before and after values. Look entries up with `findEntry()` so the "before" values are the ones the tool started from.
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

On Pro, your own write tools and tool packs also get the change log and summary cards. See [Pro: your own tools](pro.md#your-own-tools).
