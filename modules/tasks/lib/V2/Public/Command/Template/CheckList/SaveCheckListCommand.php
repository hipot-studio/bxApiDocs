<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList;

use Bitrix\Main\Error;
use Bitrix\Main\ArgumentException;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Tasks\CheckList\Exception\CheckListException;
use Bitrix\Tasks\Control\Exception\TemplateNotFoundException;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListItemCycleException;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListItemForeignEntityException;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListMergeException;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopyException;
use Bitrix\Tasks\V2\Internal\Service\CheckList\Copy\CopySource;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Bitrix\Tasks\V2\Internal\Entity;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Exception;

class SaveCheckListCommand extends AbstractCommand
{
	public function __construct(
		public readonly Entity\Template $template,
		#[PositiveNumber]
		public readonly int $updatedBy,
		public readonly ?Entity\Template $taskBeforeUpdate = null,
		public readonly ?CopySource $copySource = null,
		public readonly bool $resolveCurrentState = false,
	)
	{
	}

	protected function executeInternal(): Result
	{
		$result = new Result();

		$handler = Container::getInstance()->get(SaveCheckListCommandHandler::class);

		try
		{
			$collection = $handler($this);

			return $result->setData($collection->toArray());
		}
		catch (TemplateNotFoundException $e)
		{
			return $result->addError(new Error($e->getMessage(), 'TEMPLATE_NOT_FOUND'));
		}
		catch (CheckListItemCycleException $e)
		{
			return $result->addError(new Error(
				$e->getMessage(),
				'CHECKLIST_ITEM_CYCLE',
				['id' => $e->getItemId(), 'parentId' => $e->getParentId()],
			));
		}
		catch (CheckListItemForeignEntityException $e)
		{
			return $result->addError(new Error(
				$e->getMessage(),
				'CHECKLIST_ITEM_FOREIGN_ENTITY',
				['id' => $e->getItemId()],
			));
		}
		catch (CopyException $e)
		{
			return $result->addError(new Error($e->getMessage(), $e->getErrorCode()));
		}
		catch (CheckListMergeException $e)
		{
			return $result->addErrors($e->getErrors());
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
