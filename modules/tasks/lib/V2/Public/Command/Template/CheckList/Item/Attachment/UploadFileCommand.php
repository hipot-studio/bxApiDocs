<?php

declare(strict_types=1);

namespace Bitrix\Tasks\V2\Public\Command\Template\CheckList\Item\Attachment;

use Bitrix\Main\Error;
use Bitrix\Main\Loader;
use Bitrix\Main\Validation\Rule\NotEmpty;
use Bitrix\Main\Validation\Rule\PositiveNumber;
use Bitrix\Tasks\V2\Internal\DI\Container;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListItemForeignEntityException;
use Bitrix\Tasks\V2\Internal\Exception\CheckList\CheckListNotFoundException;
use Bitrix\Tasks\V2\Internal\Result\Result;
use Bitrix\Tasks\V2\Public\Command\AbstractCommand;
use Throwable;

class UploadFileCommand extends AbstractCommand
{
	public function __construct(
		#[PositiveNumber]
		public readonly int $checkListItemId,
		#[PositiveNumber]
		public readonly int $templateId,
		#[NotEmpty]
		public readonly string $name,
		#[NotEmpty]
		public readonly string $content,
		#[PositiveNumber]
		public readonly int $userId,
	)
	{
	}

	protected function executeInternal(): Result
	{
		$result = new Result();

		if (!Loader::includeModule('disk'))
		{
			return $result->addError(new Error('Disk module is not installed.', 'ATTACHMENT_UPLOAD_FAILED'));
		}

		$handler = Container::getInstance()->get(UploadFileHandler::class);

		try
		{
			return $result->setId($handler($this));
		}
		catch (CheckListItemForeignEntityException $e)
		{
			return $result->addError(new Error($e->getMessage(), 'CHECKLIST_ITEM_FOREIGN_ENTITY'));
		}
		catch (CheckListNotFoundException $e)
		{
			return $result->addError(new Error($e->getMessage(), 'CHECKLIST_ITEM_NOT_FOUND'));
		}
		catch (Throwable $e)
		{
			return $result->addError(new Error($e->getMessage(), 'ATTACHMENT_UPLOAD_FAILED'));
		}
	}
}
