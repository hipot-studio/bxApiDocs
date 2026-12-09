<?php

declare(strict_types=1);

namespace Bitrix\Bizproc\Internal\Exception\Approval;

use Bitrix\Bizproc\Internal\Exception\Exception;

/**
 * A condition of an approval rule that could not be answered at all - not "did not match", but no answer:
 * the document broke the regular expression of the rule, or the check itself failed.
 */
class ConditionFailedException extends Exception
{
	public function __construct(string $message, ?\Throwable $previous = null)
	{
		parent::__construct(message: $message, previous: $previous);
	}
}
