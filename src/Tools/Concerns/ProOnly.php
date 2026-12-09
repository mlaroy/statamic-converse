<?php

namespace Cascadia\StatamicConverse\Tools\Concerns;

use Cascadia\StatamicConverse\Support\Edition;

/**
 * Pro tools refuse on a free site, even when an agent lists them by hand
 * instead of through the ToolRegistry.
 */
trait ProOnly
{
    protected function proRefusal(): ?string
    {
        return Edition::isPro()
            ? null
            : 'This is part of Converse Pro, and this site uses the free edition, so it can\'t run here.';
    }
}
