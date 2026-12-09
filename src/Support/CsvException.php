<?php

namespace Cascadia\StatamicConverse\Support;

use RuntimeException;

/**
 * A CSV that can't be read, with a message the bot can pass on.
 */
class CsvException extends RuntimeException {}
