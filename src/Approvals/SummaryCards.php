<?php

namespace Cascadia\StatamicConverse\Approvals;

use Cascadia\StatamicConverse\Support\Edition;

/**
 * Pro: approval cards that summarise big batches. This is the one switch;
 * ApprovalList and the batch tools ask here.
 */
class SummaryCards
{
    /** Batches bigger than this get a summary card. */
    public const FROM = 10;

    /** The most entries one call can change: free keeps 0.1's limit. */
    public const FREE_MAX_BATCH = 20;

    public const PRO_MAX_BATCH = 100;

    public static function enabled(): bool
    {
        return Edition::isPro();
    }

    public static function maxBatch(): int
    {
        return static::enabled() ? static::PRO_MAX_BATCH : static::FREE_MAX_BATCH;
    }
}
