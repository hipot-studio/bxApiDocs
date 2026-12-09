<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\CheckList\TaskLink;

use Bitrix\Main\Error;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Exception;

class CreateTaskFromItemCommand extends AbstractCommand
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $itemId,
		#[PositiveNumber]
		public readonly int $createdBy,
		public readonly ?Entity\Task $task = null,
	)
	{

	}

	protected function executeInternal(): Result
	{
		$handler = Container::getInstance()->get(CreateTaskFromItemHandler::class);

		try
		{
			return $handler($this);
		}
		catch (Exception $e)
		{
			return (new Result())->addError(Error::createFromThrowable($e));
		}
	}
}
