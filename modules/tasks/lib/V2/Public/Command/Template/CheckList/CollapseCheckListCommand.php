<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList;

use Bitrix\Main\Error;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListItemForeignEntityException;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListNotFoundException;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Exception;

class CollapseCheckListCommand extends AbstractCommand
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $checkListId,
		#[PositiveNumber]
		public readonly int $userId,
		public readonly ?int $templateId = null,
	)
	{
	}

	protected function executeInternal(): Result
	{
		$result = new Result();

		$handler = Container::getInstance()->get(CollapseCheckListCommandHandler::class);

		try
		{
			$handler($this);

			return $result;
		}
		catch (CheckListItemForeignEntityException $e)
		{
			return $result->addError(new Error($e->getMessage(), 'CHECKLIST_ITEM_FOREIGN_ENTITY'));
		}
		catch (CheckListNotFoundException $e)
		{
			return $result->addError(new Error($e->getMessage(), 'CHECKLIST_ITEM_NOT_FOUND'));
		}
		catch (Exception $e)
		{
			return $result->addError(Error::createFromThrowable($e));
		}
	}
}
