<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Internal\Service\CheckList;

use Bitrix\Main;
use Bitrix\Tasks\Util;
use RuntimeException;

class TaskCheckListMutationResultException extends RuntimeException
{
	public function __construct(private readonly Main\Result|Util\Result $result)
	{
		parent::__construct('Checklist mutation failed.');
	}

	public function getResult(): Main\Result|Util\Result
	{
		return $this->result;
	}
}
