<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item;

use Bitrix\Main\ArgumentException;
use Bitrix\Main\Error;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Main\Validation\Rule\Recursive\Validatable;
use Bitrix\Main\Validation\ValidationResult;
use Bitrix\Tasks\CheckList\Exception\CheckListException;
use Bitrix\Tasks\Control\Exception\TemplateNotFoundException;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListItemForeignEntityException;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListNotFoundException;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Exception;

class AddCheckListItemCommand extends AbstractCommand
{
	public function __construct(
		#[Validatable]
		public readonly Entity\CheckList\CheckListItem $item,
		#[PositiveNumber]
		public readonly int $templateId,
		#[PositiveNumber]
		public readonly int $userId,
	)
	{
	}

	protected function validateInternal(): ValidationResult
	{
		$validationResult = parent::validateInternal();
		if (!$validationResult->isSuccess())
		{
			return $validationResult;
		}

		if ($this->item->title === null || trim($this->item->title) === '')
		{
			$validationResult->addError(new Error('Property "title" must be set'));
		}

		$attachments = $this->item->attachments;

		if (($this->item->parentId ?? 0) === 0 && $attachments !== null && !$attachments->isEmpty())
		{
			$validationResult->addError(
				new Error('Property "attachments" is not supported for an item without a parent'),
			);
		}

		return $validationResult;
	}

	protected function executeInternal(): Result
	{
		$result = new Result();

		$handler = Container::getInstance()->get(AddCheckListItemHandler::class);

		try
		{
			return $result->setObject($handler($this));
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
