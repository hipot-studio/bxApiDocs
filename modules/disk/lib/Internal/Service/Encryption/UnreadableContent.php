<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Encryption;

/**
 * The bytes of the content could not be read: the answer is left for a later check.
 *
 * @internal
 */
final class UnreadableContent extends \RuntimeException
{
}
