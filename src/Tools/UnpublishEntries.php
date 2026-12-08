<?php

namespace Cascadia\StatamicConverse\Tools;

/**
 * Unpublishes entries: they leave the website but nothing is deleted.
 */
class UnpublishEntries extends PublishEntries
{
    protected bool $publish = false;
}
