<?php

declare(strict_types=1);

namespace Tcrawf\Zebra\Exception;

use Symfony\Component\Console\Exception\RuntimeException;

/**
 * Exception thrown when the user would have to choose between several matches, but the input is not interactive.
 * It extends a console exception, so that commands that do not catch it show the message without a source location.
 */
class AmbiguousInputException extends RuntimeException
{
}
