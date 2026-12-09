<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\Edition;

/**
 * Pro: the content tools. This is the one switch; the ToolRegistry only
 * hands these out when it says yes, so free sites never see them.
 * Sites can trim the list with config('statamic-converse.pro_tools').
 */
class ContentTools
{
    /** @var list<class-string> */
    public const TOOLS = [
        DescribeCollection::class,
        LoadTools::class,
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
    ];

    public static function enabled(): bool
    {
        return Edition::isPro();
    }

    /**
     * @return list<class-string>
     */
    public static function classes(): array
    {
        return static::enabled() ? array_values((array) config('statamic-converse.pro_tools', static::TOOLS)) : [];
    }
}
