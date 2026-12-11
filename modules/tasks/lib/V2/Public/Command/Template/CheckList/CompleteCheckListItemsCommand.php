<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Validation\Rule\ElementsType;
use Bitrix\Main\Validation\Rule\Enum\Type;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Tasks\CheckList\Exception\CheckListException;
use Bitrix\Tasks\Control\Exception\TemplateNotFoundException;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListItemForeignEntityException;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListNotFoundException;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Exception;

class CompleteCheckListItemsCommand extends AbstractCommand
{
	public function __construct(
		#[ElementsType(typeEnum: Type::Numeric)]
		public readonly array $ids,
		#[PositiveNumber]
		public readonly int $userId,
		public readonly ?int $templateId = null,
	)
	{
	}

	protected function executeInternal(): Result
	{
		$result = new Result();

		$handler = Container::getInstance()->get(CompleteCheckListItemsHandler::class);

		try
		{
			$entity = $handler($this);

			return $result->setData($entity->getEntities());
		}
		catch (CheckListItemForeignEntityException $e)
		{
			return $result->addError(new Error($e->getMessage(), 'CHECKLIST_ITEM_FOREIGN_ENTITY'));
		}
		catch (CheckListNotFoundException $e)
		{
			return $result->addError(new Error($e->getMessage(), 'CHECKLIST_ITEM_NOT_FOUND'));
		}
		catch (TemplateNotFoundException $e)
		{
			return $result->addError(new Error($e->getMessage(), 'TEMPLATE_NOT_FOUND'));
		}
		catch (CheckListException $e)
		{
			return $result->addError(new Error($e->getMessage(), 'CHECKLIST_MERGE_FAILED'));
		}
		catch (ArgumentException $e)
		{
			return $result->addError(new Error($e->getMessage(), 'CHECKLIST_INVALID_ARGUMENT'));
		}
		catch (Exception $e)
		{
			return $result->addError(Error::createFromThrowable($e));
		}
	}
}
