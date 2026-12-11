<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Exception\Task;

class NegativeElapsedTimeException extends ElapsedTimeException
{
	public const CODE = 'NEGATIVE_ELAPSED_TIME';
}
