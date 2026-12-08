<?php

namespace Cascadia\StatamicConverse\Support;

use RuntimeException;

/**
 * The tool can't tell which Statamic user is asking. The message says why,
 * in words the bot can pass on to the person.
 */
class CannotActException extends RuntimeException {}
