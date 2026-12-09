<?php

use Cascadia\StatamicConverse\Http\Middleware\CanUseConverseAssistant;
use Cascadia\StatamicConverse\Tools\CreateEntry;
use Cascadia\StatamicConverse\Tools\CreateTerm;
use Cascadia\StatamicConverse\Tools\DescribeCollection;
use Cascadia\StatamicConverse\Tools\GetEntry;
use Cascadia\StatamicConverse\Tools\GetGlobals;
use Cascadia\StatamicConverse\Tools\ImportCsv;
use Cascadia\StatamicConverse\Tools\InspectCsv;
use Cascadia\StatamicConverse\Tools\InspectPdf;
use Cascadia\StatamicConverse\Tools\ListAssetFolders;
use Cascadia\StatamicConverse\Tools\ListChatFiles;
use Cascadia\StatamicConverse\Tools\ListGlobals;
use Cascadia\StatamicConverse\Tools\ListTerms;
use Cascadia\StatamicConverse\Tools\PreviewCsvImport;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\RenameTerm;
use Cascadia\StatamicConverse\Tools\SearchAssets;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Cascadia\StatamicConverse\Tools\TagEntries;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Cascadia\StatamicConverse\Tools\UpdateAsset;
use Cascadia\StatamicConverse\Tools\UpdateEntry;
use Cascadia\StatamicConverse\Tools\UpdateGlobals;
use Cascadia\StatamicConverse\Tools\UploadAttachment;

return [

    /*
    |--------------------------------------------------------------------------
    | Bot
    |--------------------------------------------------------------------------
    |
    | The Converse bot the control panel chat talks to: the name you gave it
    | with Converse::agent('name', YourAgent::class) in routes/bot.php.
    |
    */

    'bot' => env('STATAMIC_CONVERSE_BOT'),

    /*
    |--------------------------------------------------------------------------
    | AI provider
    |--------------------------------------------------------------------------
    |
    | The laravel/ai provider the example agent uses (anthropic, openai,
    | gemini, ...). Leave it empty to use laravel/ai's own default, which is
    | "openai". Set it when you use another provider, e.g. anthropic.
    |
    */

    'provider' => env('STATAMIC_CONVERSE_PROVIDER'),

    /*
    |--------------------------------------------------------------------------
    | Control panel connection
    |--------------------------------------------------------------------------
    |
    | The Converse web connection the CP chat uses. The add-on defines it for
    | you (driver "web") and always puts it behind these middleware, so only
    | signed-in users with the "use converse assistant" permission reach it.
    | Add this connection to your bot: ->connections(['cp', 'slack']).
    |
    */

    'connection' => env('STATAMIC_CONVERSE_CONNECTION', 'cp'),

    'middleware' => ['web', 'auth', CanUseConverseAssistant::class],

    /*
    |--------------------------------------------------------------------------
    | Chat app channels
    |--------------------------------------------------------------------------
    |
    | On Slack, Telegram and other chat apps the tools only run in direct
    | messages. In a channel, messages from several people can end up in one
    | turn, so someone could get the bot to act with another person's
    | account. Turn this on only if you trust everyone in those channels.
    | The control panel chat and the terminal aren't affected.
    |
    */

    'channels' => (bool) env('STATAMIC_CONVERSE_CHANNELS', false),

    /*
    |--------------------------------------------------------------------------
    | Navigation
    |--------------------------------------------------------------------------
    |
    | The label and icon of the control panel item under Tools. The icon is
    | any name from Statamic's icon set.
    |
    */

    'nav_label' => env('STATAMIC_CONVERSE_NAV_LABEL', 'Assistant'),

    'nav_icon' => env('STATAMIC_CONVERSE_NAV_ICON', 'ai-chat-spark'),

    /*
    |--------------------------------------------------------------------------
    | Search index
    |--------------------------------------------------------------------------
    |
    | Optional. A Statamic search index (config/statamic/search.php) that
    | search_entries uses for text searches, so it can match page content and
    | not only titles. Leave it empty to match titles and slugs. Results are
    | still limited to collections the person can view.
    |
    */

    'search_index' => env('STATAMIC_CONVERSE_SEARCH_INDEX'),

    /*
    | Let the add-on define that index for you (the installer turns this on
    | when you choose "create a new index"). It's only used when the site
    | doesn't already define an index with that name in its own search config.
    | Collections: handles separated by commas, or * for all of them.
    */

    'create_search_index' => (bool) env('STATAMIC_CONVERSE_CREATE_INDEX', false),

    'search_index_collections' => env('STATAMIC_CONVERSE_INDEX_COLLECTIONS', '*'),

    'search_index_fields' => env('STATAMIC_CONVERSE_INDEX_FIELDS', 'title,content'),

    'search_index_drafts' => (bool) env('STATAMIC_CONVERSE_INDEX_DRAFTS', true),

    /*
    |--------------------------------------------------------------------------
    | Tools
    |--------------------------------------------------------------------------
    |
    | The tools app(ToolRegistry::class)->tools() hands to your agent. Other
    | packages (tool packs) add theirs from their service providers, so you
    | don't need to list them here. Remove any you don't want the bot to have.
    |
    */

    'tools' => [
        SearchEntries::class,
        GetEntry::class,
        PublishEntries::class,
        UnpublishEntries::class,
    ],

    /*
    | Pro edition: the content tools (create and edit entries, taxonomy terms,
    | assets and uploads from the chat, globals, and read tools that help the
    | model). Only handed out on
    | Pro. Remove any you don't want the bot to have.
    */

    'pro_tools' => [
        DescribeCollection::class,
        ListTerms::class,
        SearchAssets::class,
        ListAssetFolders::class,
        ListChatFiles::class,
        ListGlobals::class,
        GetGlobals::class,
        InspectCsv::class,
        InspectPdf::class,
        PreviewCsvImport::class,
        CreateEntry::class,
        UpdateEntry::class,
        CreateTerm::class,
        RenameTerm::class,
        TagEntries::class,
        UploadAttachment::class,
        UpdateAsset::class,
        UpdateGlobals::class,
        ImportCsv::class,
    ],

    /*
    | Pro edition: the most rows a CSV import reads. Bigger files are refused
    | with a message asking for smaller ones.
    */

    'csv_max_rows' => (int) env('STATAMIC_CONVERSE_CSV_MAX_ROWS', 500),

    /*
    | Pro edition: the largest PDF (in MB) and the most pages inspect_pdf
    | reads. Bigger files are refused with a message.
    */

    'pdf_max_mb' => (int) env('STATAMIC_CONVERSE_PDF_MAX_MB', 20),
    'pdf_max_pages' => (int) env('STATAMIC_CONVERSE_PDF_MAX_PAGES', 30),

    /*
    |--------------------------------------------------------------------------
    | Revisions
    |--------------------------------------------------------------------------
    |
    | What write tools do with entries in collections that use revisions.
    | "refuse": nothing changes; the user is told to make it in the CP.
    | "working_copy": field changes are saved as a working copy for review.
    | Publishing and unpublishing are always refused on these collections.
    |
    */

    'revisions' => 'refuse',

    /*
    |--------------------------------------------------------------------------
    | Raw HTML in Markdown fields (Pro)
    |--------------------------------------------------------------------------
    |
    | Markdown written by the assistant has raw HTML stripped and unsafe links
    | (javascript: and the like) removed, the same as Bard. Turn this on only
    | if everyone who can approve changes is trusted to check the HTML.
    |
    */

    'markdown_html' => (bool) env('STATAMIC_CONVERSE_MARKDOWN_HTML', false),

    /*
    |--------------------------------------------------------------------------
    | Migrations
    |--------------------------------------------------------------------------
    |
    | Load the Laravel AI SDK and Converse migrations (and this add-on's own)
    | automatically. Turn this off if you publish and manage them yourself.
    |
    */

    'migrations' => true,

];
