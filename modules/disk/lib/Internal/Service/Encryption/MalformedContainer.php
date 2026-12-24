<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Encryption;

/**
 * The compound file breaks its own structure: such content is not taken for an encrypted document.
 *
 * @internal
 */
final class MalformedContainer extends \RuntimeException
{
}
