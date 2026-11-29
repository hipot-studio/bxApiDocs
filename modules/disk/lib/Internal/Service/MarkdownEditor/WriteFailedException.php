<?php

declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\MarkdownEditor;

use Bitrix\Main\SystemException;

/**
 * A record of a technical failure of a Markdown save in the error journal: the message is already masked and the
 * trace carries no arguments, see {@see WriteFailureLogger::log()}.
 */
final class WriteFailedException extends SystemException
{
}
