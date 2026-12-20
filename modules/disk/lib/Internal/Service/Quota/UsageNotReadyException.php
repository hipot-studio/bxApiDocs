<?php
declare(strict_types=1);

namespace Bitrix\Disk\Internal\Service\Quota;

use RuntimeException;

/**
 * The used size of an employee is asked inside a section that must not aggregate it, and nobody
 * counted it before the section was entered. The question is not taken for a yes: the caller
 * refuses the operation with a state it can retry once the size is counted.
 */
class UsageNotReadyException extends RuntimeException
{
	public function __construct(public readonly int $userId)
	{
		parent::__construct("Used size of user {$userId} is not counted yet.");
	}
}
