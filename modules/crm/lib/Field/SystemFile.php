<?php

namespace Bitrix\Crm\Field;

use Bitrix\Crm\Controller\ErrorCode;
use Bitrix\Crm\Field;
use Bitrix\Crm\Item;
use Bitrix\Crm\Service\Container;
use Bitrix\Crm\Service\Context;
use Bitrix\Crm\Service\FileUploader;
use Bitrix\Main\Result;

abstract class SystemFile extends Field
{
	protected FileUploader $fileUploader;

	public function __construct(string $name, array $description)
	{
		parent::__construct($name, $description);

		$this->fileUploader = Container::getInstance()->getFileUploader();
	}

	protected function processLogic(Item $item, Context $context = null): Result
	{
		if (!$item->isChanged($this->getName()) || $this->isItemValueEmpty($item))
		{
			return new Result();
		}

		$fileId = (int)$item->get($this->getName());
		if ($fileId === (int)$item->remindActual($this->getName()))
		{
			return new Result();
		}

		if (!$this->canBindFile($item, $fileId))
		{
			return (new Result())->addError(ErrorCode::getFileNotAllowedError($this->getTitle()));
		}

		return $this->checkBoundFile($fileId);
	}

	protected function canBindFile(Item $item, int $fileId): bool
	{
		return $this->fileUploader->canBindFile($this, $fileId);
	}

	abstract protected function checkBoundFile(int $fileId): Result;
}
