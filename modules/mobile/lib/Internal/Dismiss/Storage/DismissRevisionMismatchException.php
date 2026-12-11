<?php

declare(strict_types=1);

namespace Bitrix\Mobile\Internal\Dismiss\Storage;

/**
 * A conditional write met a list another write has moved on from: nothing is written, the caller reads
 * the list again and decides anew.
 */
final class DismissRevisionMismatchException extends \RuntimeException
{
}
